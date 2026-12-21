<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Models\GatewayPayment;
use App\Models\GatewayRefund;
use App\Models\Payment;
use App\Models\WalletTopup;
use App\Services\ActivityLoggerService;
use App\Services\SettlementService;
use App\Support\Payments\Checkout;
use App\Support\Payments\GatewayEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 33: starts GCash / Maya checkouts at the gateway in use, applies their webhooks to the
 * ride payment or top-up, and refunds through the gateway (docs/PAYMENTS.md).
 */
class GatewayPaymentService
{
    public const GATEWAYS = ['paymongo', 'xendit'];

    public const METHODS = ['GCASH', 'MAYA'];

    public function __construct(
        private readonly SettlementService $settlement,
        private readonly ActivityLoggerService $logger,
    ) {}

    /** The adapter for a gateway, built from its settings. */
    public static function make(string $name): PaymentGateway
    {
        $c = config('services.payments.'.$name, []);

        return match ($name) {
            'paymongo' => new PayMongoGateway((string) ($c['secret_key'] ?? ''), (string) ($c['webhook_secret'] ?? '')),
            'xendit' => new XenditGateway((string) ($c['secret_key'] ?? ''), (string) ($c['callback_token'] ?? '')),
            default => throw new \InvalidArgumentException("Unknown payment gateway {$name}."),
        };
    }

    /** The gateway new payments go to (PAYMENTS_GATEWAY). */
    public function current(): PaymentGateway
    {
        return app(PaymentGateway::class);
    }

    /** True when GCash and Maya can be offered: the gateway in use has its keys. */
    public function enabled(): bool
    {
        return $this->current()->configured();
    }

    /** Opens a checkout for a ride payment, top-up or invoice. Throws GatewayError when refused. */
    public function start(Model $payable, string $purpose, string $method, float $amount, string $description, ?string $linkRef = null): GatewayPayment
    {
        $gateway = $this->current();
        $row = GatewayPayment::create([
            'gateway' => $gateway->name(), 'purpose' => $purpose, 'method' => $method,
            'payable_type' => $payable->getMorphClass(), 'payable_id' => $payable->getKey(),
            'amount' => round($amount, 2), 'status' => 'PENDING',
        ]);

        try {
            $result = $gateway->createCheckout(new Checkout($row->id, $method, $amount, $description,
                route('payments.return', ['result' => 'done']), route('payments.return', ['result' => 'failed']), $linkRef));
        } catch (\Throwable $e) {
            $row->update(['status' => 'FAILED']);
            throw $e;
        }
        $row->update(['checkout_ref' => $result->checkoutRef, 'checkout_url' => $result->checkoutUrl]);

        return $row;
    }

    /**
     * Applies a checked webhook. Returns [http status, message]. Replays are acknowledged without
     * change; a wrong amount is refused and logged.
     *
     * @return array{0: int, 1: string}
     */
    public function handleWebhook(PaymentGateway $gateway, Request $request): array
    {
        $event = $gateway->parseWebhook($request);   // throws InvalidWebhook first
        if (! $event) {
            return [200, 'Ignored.'];
        }

        $row = GatewayPayment::where('gateway', $gateway->name())->where('checkout_ref', $event->checkoutRef)->first();
        if (! $row) {
            $this->logger->log('payment_webhook_rejected', null, null, ['provider' => $gateway->name(), 'reason' => 'Unknown checkout', 'reference' => $event->checkoutRef]);

            return [404, 'Payment not found.'];
        }
        if ($event->type === GatewayEvent::PAID && abs((float) $row->amount - $event->amount) >= 0.005) {
            $this->logger->log('payment_webhook_amount_mismatch', $row, null, ['expected' => (float) $row->amount, 'received' => $event->amount]);

            return [422, 'The amount does not match.'];
        }

        return DB::transaction(function () use ($row, $event) {
            $row = GatewayPayment::whereKey($row->id)->lockForUpdate()->first();
            if ($row->status !== 'PENDING') {
                return [200, 'Already processed.'];
            }
            if ($event->type === GatewayEvent::FAILED) {
                $row->update(['status' => 'FAILED', 'payment_ref' => $event->paymentRef]);
                $this->failed($row);

                return [200, 'Marked as failed.'];
            }
            $row->update(['status' => 'PAID', 'payment_ref' => $event->paymentRef, 'paid_at' => now()]);
            $this->paid($row);

            return [200, 'Payment confirmed.'];
        });
    }

    /**
     * Sends money back through the gateway and records why. Throws GatewayError if refused,
     * DomainException if more than what is left.
     */
    public function refund(GatewayPayment $row, float $amount, string $reason, ?string $adjustmentId = null, ?string $byUserId = null): GatewayRefund
    {
        $amount = round($amount, 2);
        if ($amount <= 0 || $amount > $row->refundable() + 0.001) {
            throw new \DomainException('Only ₱'.number_format($row->refundable(), 2).' of this payment can still be refunded.');
        }
        $ref = self::make($row->gateway)->refund((string) $row->payment_ref, $amount, $reason);

        return DB::transaction(function () use ($row, $amount, $reason, $adjustmentId, $byUserId, $ref) {
            $row = GatewayPayment::whereKey($row->id)->lockForUpdate()->first();
            $refunded = round((float) $row->refunded_amount + $amount, 2);
            $row->update(['refunded_amount' => $refunded, 'status' => $refunded >= (float) $row->amount - 0.001 ? 'REFUNDED' : 'PAID']);
            $refund = GatewayRefund::create(['gateway_payment_id' => $row->id, 'amount' => $amount, 'reason' => $reason, 'refund_ref' => $ref,
                'money_adjustment_id' => $adjustmentId, 'created_by' => $byUserId]);
            $this->logger->log('gateway_refund', $row, null, ['amount' => $amount, 'gateway' => $row->gateway, 'reason' => $reason]);

            return $refund;
        });
    }

    private function paid(GatewayPayment $row): void
    {
        $payable = $row->payable;
        if ($payable instanceof Payment && $payable->status === 'PENDING') {
            $payable->update(['status' => 'PAID', 'paid_at' => now(), 'payment_method' => $row->method, 'reference_number' => $row->payment_ref]);
        } elseif ($payable instanceof Payment) {
            // Paid after the ride was cancelled or paid in cash: send it back once this commits.
            DB::afterCommit(fn () => app(RidePaymentService::class)->refundLatePayment($row->fresh(), $payable->fresh()));
        } elseif ($payable instanceof WalletTopup && $payable->status === 'PENDING') {
            $payable->update(['status' => 'PAID', 'paid_at' => now()]);
            $this->settlement->topUpWallet($payable->driver_id, (float) $payable->amount, $row->method, $row->payment_ref ?: $row->id);
        } elseif ($payable && method_exists($payable, 'markPaid')) {
            $payable->markPaid($row);
        }
        $this->logger->log('gateway_payment_paid', $row, null, ['gateway' => $row->gateway, 'purpose' => $row->purpose, 'amount' => (float) $row->amount]);
    }

    private function failed(GatewayPayment $row): void
    {
        // A ride stays PENDING: the passenger can try again, or pay the driver in cash.
        if ($row->payable instanceof WalletTopup && $row->payable->status === 'PENDING') {
            $row->payable->update(['status' => 'FAILED']);
        } elseif ($row->payable && method_exists($row->payable, 'markFailed')) {
            $row->payable->markFailed($row);   // Phase 45.4: a Pitaka top-up
        }
    }
}
