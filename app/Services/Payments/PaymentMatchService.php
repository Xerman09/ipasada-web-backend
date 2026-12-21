<?php

namespace App\Services\Payments;

use App\Models\FraudFlag;
use App\Models\GatewayPayment;
use App\Models\Payment;
use App\Models\PitakaTopup;
use App\Models\WalletTopup;
use App\Services\ActivityLoggerService;
use App\Services\AlertService;
use App\Support\Payments\GatewayError;
use App\Support\Payments\SettledTransaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Phase 33.6: once a day, the gateway's settled payments are matched against the rides, top-ups
 * and invoices we marked paid. Each mismatch becomes a PAYMENT_MISMATCH fraud flag; a refund we
 * still owe is tried again first. The fee each payment cost is saved on it.
 */
class PaymentMatchService
{
    public const NOT_SETTLED = 'NOT_SETTLED';         // we marked it paid; the gateway has no such payment

    public const AMOUNT_DIFFERS = 'AMOUNT_DIFFERS';   // both have it, for different amounts

    public const UNKNOWN_PAYMENT = 'UNKNOWN_PAYMENT'; // the gateway took money we have no record of

    public const REFUND_OWED = 'REFUND_OWED';         // a ride not taken (or paid twice) still not refunded

    public function __construct(
        private readonly RidePaymentService $rides,
        private readonly ActivityLoggerService $logger,
    ) {}

    /** @return array{matched: int, issues: list<array{issue: string, gateway: string, ref: string}>} */
    public function matchDay(CarbonInterface $day): array
    {
        $matched = 0;
        $issues = [];
        foreach (GatewayPaymentService::GATEWAYS as $name) {
            $gateway = GatewayPaymentService::make($name);
            if (! $gateway->configured()) {
                continue;
            }
            // A payment made just before midnight can settle on the next day at the gateway, so the
            // days either side are read too.
            try {
                $today = collect($gateway->settledOn($day))->keyBy('paymentRef');
                $around = $today->union(collect($gateway->settledOn($day->copy()->subDay()))->keyBy('paymentRef'))
                    ->union(collect($gateway->settledOn($day->copy()->addDay()))->keyBy('paymentRef'));
            } catch (GatewayError $e) {
                // Nothing can be matched without the gateway's list: say so, and match the others.
                AlertService::problem("payment-match-{$name}", 'Could not read '.ucfirst($name).' payments',
                    'The daily payment match could not read '.ucfirst($name).': '.$e->getMessage());
                $this->logger->log('payments_match_failed', null, null, ['gateway' => $name, 'error' => mb_substr($e->getMessage(), 0, 300)]);

                continue;
            }

            $ours = GatewayPayment::where('gateway', $name)->whereIn('status', ['PAID', 'REFUNDED'])
                ->whereBetween('paid_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])->get();
            foreach ($ours as $row) {
                /** @var SettledTransaction|null $t */
                $t = $around->get($row->payment_ref);
                if (! $t) {
                    $issues[] = $this->flag(self::NOT_SETTLED, $row->gateway, (string) $row->payment_ref, $row, null);
                } elseif (abs($t->amount - (float) $row->amount) >= 0.005) {
                    $issues[] = $this->flag(self::AMOUNT_DIFFERS, $row->gateway, (string) $row->payment_ref, $row, $t);
                } else {
                    $row->update(['fee' => $t->fee]);
                    $matched++;
                }
            }

            $known = GatewayPayment::where('gateway', $name)->whereIn('payment_ref', $today->keys())->pluck('payment_ref')->all();
            foreach ($today->except($known) as $ref => $t) {
                $issues[] = $this->flag(self::UNKNOWN_PAYMENT, $name, (string) $ref, null, $t);
            }
        }

        foreach ($this->refundsOwed() as $row) {
            $this->rides->refundLatePayment($row, $row->payable);
            if ($row->fresh()->refundable() > 0) {
                $issues[] = $this->flag(self::REFUND_OWED, $row->gateway, (string) $row->payment_ref, $row, null);
            }
        }

        $this->logger->log('payments_matched', null, null, ['day' => $day->toDateString(), 'matched' => $matched, 'issues' => count($issues)]);
        if ($issues) {
            AlertService::problem('payment-match-'.$day->toDateString(), count($issues).' online payments do not match',
                'The daily match of GCash and Maya payments for '.$day->toFormattedDateString().' found '.count($issues).' that do not match. Open Fraud flags in the portal to review them.');
        }

        return ['matched' => $matched, 'issues' => $issues];
    }

    /**
     * Ride payments the gateway still holds for a ride that was not taken or was paid in cash.
     *
     * @return Collection<int, GatewayPayment>
     */
    private function refundsOwed(): Collection
    {
        return GatewayPayment::with('payable')->where('purpose', GatewayPayment::RIDE)->where('status', 'PAID')
            ->where('paid_at', '<', now()->subHour())->get()
            ->filter(fn (GatewayPayment $g) => $g->payable instanceof Payment
                && ($g->payable->status !== 'PAID' || $g->payable->payment_method === 'CASH'))
            ->values();
    }

    /** @return array{issue: string, gateway: string, ref: string} */
    private function flag(string $issue, string $gateway, string $ref, ?GatewayPayment $row, ?SettledTransaction $t): array
    {
        $payable = $row?->payable;
        $bookingId = $payable instanceof Payment ? $payable->booking_id : null;
        $userId = match (true) {
            $payable instanceof Payment => $payable->passenger_id,
            $payable instanceof WalletTopup => $payable->driver_id,
            $payable instanceof PitakaTopup => $payable->passenger_id,
            default => null,
        };
        $evidence = array_filter([
            'issue' => $issue, 'gateway' => $gateway, 'payment_ref' => $ref, 'purpose' => $row?->purpose, 'method' => $row?->method,
            'our_amount' => $row ? (float) $row->amount : null, 'gateway_amount' => $t?->amount,
            'refundable' => $row?->refundable(), 'paid_at' => $row?->paid_at ? Carbon::parse($row->paid_at)->toIso8601String() : null, 'last_booking_id' => $bookingId,
        ], fn ($v) => $v !== null);

        $flag = FraudFlag::firstOrNew(['signal_key' => "payment:{$gateway}:{$ref}:{$issue}"]);
        $flag->fill(['type' => 'PAYMENT_MISMATCH', 'user_id' => $flag->user_id ?? $userId, 'count' => ($flag->count ?? 0) + 1,
            'evidence' => $evidence, 'last_seen_at' => now()]);
        if (! $flag->exists) {
            $flag->status = 'OPEN';
        }
        $flag->save();

        return ['issue' => $issue, 'gateway' => $gateway, 'ref' => $ref];
    }
}
