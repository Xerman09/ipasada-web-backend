<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\ErrandRefund;
use App\Models\MoneyAdjustment;
use App\Models\Trip;
use App\Models\User;
use App\Support\Text;
use Illuminate\Support\Facades\DB;

/**
 * Phase 38.2: item refunds for pabili. The passenger asks within a few days of the delivery, for
 * up to what the items cost. An admin looks at the pickup photo (items and receipt) and the
 * delivery photo, then declines, or approves and picks who pays: the driver (taken from their
 * wallet) or iPasada. Either way the passenger is paid back outside the app (GCash or cash) and
 * the reference is kept, like a fare refund. Approval is an ITEM_REFUND money adjustment, so a
 * large one waits for a second admin.
 */
class ErrandRefundService
{
    /** How long after the delivery a passenger can ask. */
    public const WINDOW_DAYS = 3;

    public function __construct(
        private readonly MoneyAdjustmentService $money,
        private readonly ActivityLoggerService $logger,
        private readonly PushNotificationService $push,
    ) {}

    /** Whether the booking's passenger can still ask for an item refund. */
    public static function canAsk(Booking $booking): bool
    {
        $errand = $booking->errand;
        if (! $errand || $errand->kind !== 'PABILI' || $booking->status !== 'COMPLETED' || (float) $errand->item_cost <= 0 || $errand->refund) {
            return false;
        }
        $deliveredAt = $booking->dropped_off_at ?? $errand->delivered_at;

        return $deliveredAt !== null && $deliveredAt->gte(now()->subDays(self::WINDOW_DAYS));
    }

    /** @throws \DomainException with a message for the passenger */
    public function request(User $passenger, Booking $booking, string $reason, ?float $amount, string $note): ErrandRefund
    {
        $errand = $booking->errand;
        if ($booking->passenger_id !== $passenger->id || ! $errand || $errand->kind !== 'PABILI') {
            throw new \DomainException('Item refunds are only for your own pabili.');
        }
        if ($booking->status !== 'COMPLETED' || $errand->item_cost === null || (float) $errand->item_cost <= 0) {
            throw new \DomainException('This pabili has no item cost to refund.');
        }
        $deliveredAt = $booking->dropped_off_at ?? $errand->delivered_at;
        if (! $deliveredAt || $deliveredAt->lt(now()->subDays(self::WINDOW_DAYS))) {
            throw new \DomainException('Item refunds can be asked within '.self::WINDOW_DAYS.' days of the delivery. Contact Help for older ones.');
        }
        if (ErrandRefund::where('errand_id', $errand->id)->exists()) {
            throw new \DomainException('You already asked for a refund on this pabili.');
        }
        $cost = (float) $errand->item_cost;
        $amount ??= $cost;
        if ($amount <= 0 || $amount > $cost) {
            throw new \DomainException('Ask for up to ₱'.number_format($cost, 2).', what the items cost.');
        }

        $refund = ErrandRefund::create([
            'errand_id' => $errand->id, 'booking_id' => $booking->id, 'passenger_id' => $passenger->id,
            'reason' => $reason, 'note' => $note, 'amount' => round($amount, 2), 'status' => 'PENDING',
        ]);
        $this->logger->log('item_refund_requested', $refund, null, ['booking_id' => $booking->id, 'amount' => (float) $refund->amount, 'reason' => $reason]);

        return $refund;
    }

    /**
     * Approves the refund: opens the ITEM_REFUND adjustment, applied now or after a second admin.
     *
     * @throws \DomainException
     */
    public function approve(User $admin, ErrandRefund $refund, float $amount, bool $chargeDriver, ?string $reference, string $note): MoneyAdjustment
    {
        return DB::transaction(function () use ($admin, $refund, $amount, $chargeDriver, $reference, $note) {
            $row = ErrandRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'PENDING') {
                throw new \DomainException('This refund was already decided.');
            }
            $cost = (float) $row->errand->item_cost;
            if ($amount <= 0 || $amount > $cost) {
                throw new \DomainException('Refund up to ₱'.number_format($cost, 2).', what the items cost.');
            }
            $driverId = $chargeDriver ? Trip::whereKey($row->booking->trip_id)->value('driver_id') : null;
            if ($chargeDriver && ! $driverId) {
                throw new \DomainException('This pabili has no driver to charge.');
            }
            $row->update([
                'status' => 'APPROVED', 'amount' => round($amount, 2), 'charge_driver' => $chargeDriver,
                'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => $note,
            ]);
            $why = 'Pabili item refund ('.(ErrandRefund::REASONS[$row->reason] ?? $row->reason).'): '.$note;

            return $this->money->itemRefund($admin, $row, round($amount, 2), $driverId, mb_substr($why, 0, 500), $reference);
        });
    }

    /** @throws \DomainException */
    public function decline(User $admin, ErrandRefund $refund, string $note): void
    {
        DB::transaction(function () use ($admin, $refund, $note) {
            $row = ErrandRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'PENDING') {
                throw new \DomainException('This refund was already decided.');
            }
            $row->update(['status' => 'DECLINED', 'decided_by' => $admin->id, 'decided_at' => now(), 'decision_note' => $note]);
        });
        $this->logger->log('item_refund_declined', $refund, null, ['note' => $note]);
        $p = $refund->passenger;
        rescue(fn () => $this->push->send($p, Text::for($p, 'Item refund declined'), Text::for($p, 'We looked at your pabili and could not refund the items: {note}', ['note' => $note]),
            ['type' => 'REFUND', 'booking_id' => $refund->booking_id]), report: true);
    }
}
