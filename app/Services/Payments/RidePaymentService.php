<?php

namespace App\Services\Payments;

use App\Models\Booking;
use App\Models\GatewayPayment;
use App\Models\Payment;
use App\Services\ActivityLoggerService;
use Illuminate\Support\Facades\Log;

/**
 * Phase 33.3: a ride paid by GCash or Maya (docs/PAYMENTS.md). GCash and Maya cannot hold money,
 * so the checkout opens when a driver accepts, the payment is taken then, and a ride that is not
 * taken (no-show, cancelled) is refunded in full. Unpaid at drop-off, the fare is paid in cash.
 */
class RidePaymentService
{
    public const ONLINE = ['GCASH', 'MAYA'];

    /** An open checkout is reused for this long; after that a new one is made. */
    private const CHECKOUT_MINUTES = 30;

    public function __construct(
        private readonly GatewayPaymentService $gateway,
        private readonly ActivityLoggerService $logger,
    ) {}

    /** True when GCash and Maya can be picked on the fare sheet. */
    public function available(): bool
    {
        return $this->gateway->enabled();
    }

    /**
     * The checkout for a ride waiting to be paid online: the open one, or a new one. Null when
     * the ride is not paid online, already paid, no longer active, or online payment is off.
     */
    public function checkoutFor(Booking $booking): ?GatewayPayment
    {
        $payment = $this->onlinePayment($booking);
        if (! $payment || $payment->status !== 'PENDING' || ! in_array($booking->status, ['ACCEPTED', 'BOARDED'], true) || ! $this->available()) {
            return null;
        }
        $open = GatewayPayment::where('payable_type', $payment->getMorphClass())->where('payable_id', $payment->id)
            ->where('status', 'PENDING')->whereNotNull('checkout_ref')
            ->where('created_at', '>=', now()->subMinutes(self::CHECKOUT_MINUTES))->latest()->first();

        // Phase 33.7: a linked GCash / Maya account is charged directly (no checkout page).
        $link = app(WalletLinkService::class)->activeLink($booking->passenger_id, $payment->payment_method);

        return $open ?? $this->gateway->start($payment, GatewayPayment::RIDE, $payment->payment_method, (float) $payment->amount,
            'iPasada ride '.strtoupper(substr($booking->id, 0, 8)), $link?->link_ref);
    }

    /** Called when a driver accepts: opens the checkout so the app can show it at once. */
    public function onAccepted(Booking $booking): void
    {
        try {
            $this->checkoutFor($booking);
        } catch (\Throwable $e) {
            // The passenger can open it again from the ride screen, or pay in cash.
            Log::warning('Could not open a ride checkout', ['booking' => $booking->id, 'error' => $e->getMessage()]);
        }
    }

    /** A ride that was not taken: refund what was paid online, in full. */
    public function releaseUnridden(Booking $booking, string $reason): void
    {
        $payment = $this->onlinePayment($booking);
        $paid = $payment ? $this->paidCheckout($payment) : null;
        if (! $paid) {
            return;
        }
        $this->refundAll($paid, $payment, $reason);
    }

    /**
     * The gateway confirmed a payment for a ride that no longer needs it (cancelled, no-show, or
     * already paid in cash): send it back at once.
     */
    public function refundLatePayment(GatewayPayment $row, Payment $payment): void
    {
        $this->refundAll($row, $payment, 'Paid after the ride was '.($payment->status === 'PAID' ? 'paid in cash' : 'cancelled').'.');
    }

    /** Payment details for the ride screen. */
    public function summary(Booking $booking): ?array
    {
        $payment = $this->onlinePayment($booking);
        if (! $payment) {
            // Phase 45.5: a Pitaka ride (PENDING while held, PAID at drop-off, FAILED when given back).
            $pitaka = Payment::where('booking_id', $booking->id)->where('payment_method', 'PITAKA')->latest()->first();

            return $pitaka ? ['method' => 'PITAKA', 'amount' => (float) $pitaka->amount, 'status' => $pitaka->status, 'checkout_status' => null, 'refunded_amount' => 0.0] : null;
        }
        $row = GatewayPayment::where('payable_type', $payment->getMorphClass())->where('payable_id', $payment->id)->latest()->first();

        return [
            'method' => $payment->payment_method,
            'amount' => (float) $payment->amount,
            'status' => $payment->status,                 // PENDING, PAID, REFUNDED, FAILED
            'checkout_status' => $row?->status,           // the latest checkout at the gateway
            'refunded_amount' => (float) ($row?->refunded_amount ?? 0),
        ];
    }

    private function onlinePayment(Booking $booking): ?Payment
    {
        return Payment::where('booking_id', $booking->id)->whereIn('payment_method', self::ONLINE)->latest()->first();
    }

    private function paidCheckout(Payment $payment): ?GatewayPayment
    {
        return GatewayPayment::where('payable_type', $payment->getMorphClass())->where('payable_id', $payment->id)
            ->where('status', 'PAID')->latest('paid_at')->first();
    }

    private function refundAll(GatewayPayment $row, Payment $payment, string $reason): void
    {
        try {
            $this->gateway->refund($row, $row->refundable(), $reason);
            if ($payment->status !== 'PAID' || $payment->payment_method !== 'CASH') {
                $payment->update(['status' => 'REFUNDED']);
            }
        } catch (\Throwable $e) {
            // Left PAID at the gateway: the daily match (33.6) raises it for Money controls.
            Log::error('Automatic ride refund failed', ['gateway_payment' => $row->id, 'error' => $e->getMessage()]);
            $this->logger->log('gateway_refund_failed', $row, null, ['reason' => $reason, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }
}
