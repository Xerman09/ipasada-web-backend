<?php

namespace App\Services;

use App\Models\DriverWallet;
use App\Models\GatewayPayment;
use App\Models\MoneyAdjustment;
use App\Models\Payment;
use App\Models\SystemConfiguration;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Payments\GatewayPaymentService;
use App\Support\Payments\GatewayError;
use App\Support\Text;
use Illuminate\Support\Facades\DB;

/**
 * Manual money changes by admins: driver-wallet credits and debits, and passenger refunds.
 * Every one needs a reason. Below MONEY_APPROVAL_THRESHOLD it takes effect at once; at or above
 * it waits until a different admin approves (the requester can never approve their own).
 * A refund marks the passenger's GCash/Maya/cash payment REFUNDED; the money itself is sent back
 * outside the system (there is no payment gateway yet), so a reference is kept.
 */
class MoneyAdjustmentService
{
    public const DEFAULT_THRESHOLD = 500.0;

    public function __construct(private ActivityLoggerService $logger, private PushNotificationService $push) {}

    public static function threshold(): float
    {
        $value = SystemConfiguration::where('key', 'MONEY_APPROVAL_THRESHOLD')->value('value');

        return is_numeric($value) ? max(0.0, (float) $value) : self::DEFAULT_THRESHOLD;
    }

    public function walletAdjustment(User $admin, string $driverId, string $kind, float $amount, string $reason, ?string $reference): MoneyAdjustment
    {
        if (! in_array($kind, ['WALLET_CREDIT', 'WALLET_DEBIT'], true) || $amount <= 0) {
            throw new \InvalidArgumentException('Invalid wallet adjustment.');
        }

        return $this->open($admin, ['kind' => $kind, 'amount' => round($amount, 2), 'driver_id' => $driverId, 'reason' => $reason, 'reference' => $reference]);
    }

    public function refund(User $admin, Payment $payment, string $reason, ?string $reference): MoneyAdjustment
    {
        if ($payment->status !== 'PAID') {
            throw new \DomainException('Only a paid fare can be refunded.');
        }
        if (MoneyAdjustment::where('payment_id', $payment->id)->whereIn('status', ['PENDING', 'APPLIED'])->exists()) {
            throw new \DomainException('This fare already has a refund.');
        }

        return $this->open($admin, ['kind' => 'PASSENGER_REFUND', 'amount' => (float) $payment->amount, 'payment_id' => $payment->id, 'reason' => $reason, 'reference' => $reference]);
    }

    /** Phase 33.4: the gateway payment a fare was paid with, if it was paid online. */
    public static function onlinePayment(Payment $payment): ?GatewayPayment
    {
        return GatewayPayment::where('payable_type', $payment->getMorphClass())->where('payable_id', $payment->id)
            ->where('status', 'PAID')->latest('paid_at')->first();
    }

    public function approve(MoneyAdjustment $adjustment, User $admin): MoneyAdjustment
    {
        if ($adjustment->requested_by === $admin->id) {
            throw new \DomainException('A second admin has to approve this. You asked for it, so you cannot approve it.');
        }

        return $this->apply($adjustment, $admin);
    }

    public function reject(MoneyAdjustment $adjustment, User $admin, string $note): void
    {
        DB::transaction(function () use ($adjustment, $admin, $note) {
            $row = MoneyAdjustment::whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'PENDING') {
                throw new \DomainException('This was already decided.');
            }
            $row->update(['status' => 'REJECTED', 'approved_by' => $admin->id, 'decided_at' => now(), 'decision_note' => $note]);
        });
        $this->logger->log('money_adjustment_rejected', $adjustment, null, ['note' => $note]);
    }

    private function open(User $admin, array $attributes): MoneyAdjustment
    {
        $adjustment = MoneyAdjustment::create([...$attributes, 'requested_by' => $admin->id]);
        $this->logger->log('money_adjustment_requested', $adjustment, null, $attributes);

        if ($adjustment->amount >= self::threshold()) {
            return $adjustment;
        }
        try {
            return $this->apply($adjustment, $admin);
        } catch (\DomainException $e) {
            // Refused when applied (for example by the gateway): close it so it can be asked again.
            $adjustment->update(['status' => 'REJECTED', 'decided_at' => now(), 'decision_note' => mb_substr($e->getMessage(), 0, 500)]);
            throw $e;
        }
    }

    private function apply(MoneyAdjustment $adjustment, User $approver): MoneyAdjustment
    {
        $adjustment = DB::transaction(function () use ($adjustment, $approver) {
            $row = MoneyAdjustment::whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'PENDING') {
                throw new \DomainException('This was already decided.');
            }

            if ($row->kind === 'PASSENGER_REFUND') {
                $payment = Payment::whereKey($row->payment_id)->lockForUpdate()->firstOrFail();
                if ($payment->status !== 'PAID') {
                    throw new \DomainException('This fare is no longer marked paid, so it cannot be refunded.');
                }
                // Phase 33.4: a fare paid through the gateway goes back the same way; a cash one is settled by hand.
                if ($online = self::onlinePayment($payment)) {
                    try {
                        app(GatewayPaymentService::class)->refund($online, min((float) $row->amount, $online->refundable()), $row->reason, $row->id, $approver->id);
                    } catch (GatewayError $e) {
                        throw new \DomainException('GCash / Maya did not accept the refund, so nothing was changed. '.$e->getMessage());
                    }
                }
                $payment->update(['status' => 'REFUNDED']);
            } else {
                $wallet = DriverWallet::firstOrCreate(['driver_id' => $row->driver_id], ['balance' => 0, 'is_locked' => false]);
                $wallet = DriverWallet::whereKey($wallet->id)->lockForUpdate()->first();
                $signed = $row->kind === 'WALLET_CREDIT' ? (float) $row->amount : -(float) $row->amount;
                $wallet->balance = round((float) $wallet->balance + $signed, 2);
                $wallet->is_locked = $wallet->balance < 0;
                $wallet->save();
                $tx = WalletTransaction::create([
                    'wallet_id' => $wallet->id, 'amount' => $signed, 'type' => 'ADJUSTMENT', 'source' => 'ADMIN',
                    'reference_id' => $row->id, 'description' => 'Adjustment: '.$row->reason,
                ]);
                $row->wallet_transaction_id = $tx->id;
            }

            $row->fill(['status' => 'APPLIED', 'approved_by' => $approver->id, 'decided_at' => now()])->save();

            return $row;
        });

        $this->logger->log('money_adjustment_applied', $adjustment, null, ['kind' => $adjustment->kind, 'amount' => (float) $adjustment->amount, 'approved_by' => $approver->id]);
        $this->notify($adjustment);

        return $adjustment;
    }

    private function notify(MoneyAdjustment $a): void
    {
        $peso = '₱'.number_format((float) $a->amount, 2);
        rescue(function () use ($a, $peso) {
            match ($a->kind) {
                'WALLET_CREDIT' => $this->push->send($a->driver, Text::for($a->driver, 'Wallet credited'), Text::for($a->driver, '{amount} was added to your wallet.', ['amount' => $peso]).' '.$a->reason, ['type' => 'WALLET_ADJUSTMENT']),
                'WALLET_DEBIT' => $this->push->send($a->driver, Text::for($a->driver, 'Wallet adjusted'), Text::for($a->driver, '{amount} was taken from your wallet.', ['amount' => $peso]).' '.$a->reason, ['type' => 'WALLET_ADJUSTMENT']),
                'PASSENGER_REFUND' => $this->push->send($p = $a->payment->passenger, Text::for($p, 'Fare refunded'), Text::for($p, 'Your {amount} fare was refunded.', ['amount' => $peso]).($a->reference ? ' '.Text::for($p, 'Reference {ref}.', ['ref' => $a->reference]) : ''), ['type' => 'REFUND', 'booking_id' => $a->payment->booking_id]),
            };
        }, report: true);
    }
}
