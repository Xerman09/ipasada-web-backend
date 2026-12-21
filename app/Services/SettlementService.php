<?php

namespace App\Services;

use App\Models\CommissionRecord;
use App\Models\DriverWallet;
use App\Models\Payment;
use App\Models\SystemConfiguration;
use App\Models\Town;
use App\Models\Trip;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Financial settlement and the driver credit wallet (Task 6.5).
 *
 * Drivers collect fares themselves (cash or e-wallet), so the platform takes its
 * commission out of the driver's prepaid credit wallet. A wallet below ₱0.00 is locked,
 * and a locked wallet cannot join a terminal queue (TerminalQueueService) until topped up.
 */
class SettlementService
{
    public const DEFAULT_COMMISSION_RATE = 0.10;

    public const TOP_UP_SOURCES = ['GCASH', 'MAYA', 'TODA_CASH'];

    public function __construct(private readonly ActivityLoggerService $logger) {}

    /** The commission rate, or the town's own rate when it has one (Phase 28). */
    public static function commissionRate(?string $town = null): float
    {
        $rate = Town::setting($town, 'DEFAULT_COMMISSION_RATE') ?? SystemConfiguration::where('key', 'DEFAULT_COMMISSION_RATE')->value('value');

        return is_numeric($rate) ? max(0.0, min(0.5, (float) $rate)) : self::DEFAULT_COMMISSION_RATE;
    }

    /**
     * Charges the commission on all of a completed trip's completed bookings. Safe to call
     * twice: a trip is settled once. Cash payments on those bookings are marked PAID.
     */
    public function settleTrip(Trip $trip): ?CommissionRecord
    {
        if ($trip->status !== 'COMPLETED') {
            throw new \LogicException('Only a completed trip can be settled.');
        }

        return DB::transaction(function () use ($trip) {
            Trip::whereKey($trip->id)->lockForUpdate()->first();
            if ($existing = CommissionRecord::where('trip_id', $trip->id)->first()) {
                return $existing;
            }

            // Commission is on the full fare: a reward discount is paid to the driver by iPasada (Phase 23).
            $completed = $trip->bookings()->where('status', 'COMPLETED')->get(['id', 'calculated_fare', 'reward_discount']);
            $gross = round((float) $completed->sum(fn ($b) => (float) $b->calculated_fare + (float) $b->reward_discount), 2);

            // Phase 45.5: a Pitaka fare not taken at drop-off is given back and paid in cash instead.
            $pitaka = app(PitakaService::class);
            Payment::whereIn('booking_id', $completed->pluck('id'))->where('payment_method', 'PITAKA')->where('status', 'PENDING')
                ->get()->each(function (Payment $p) use ($pitaka) {
                    $pitaka->release($p->booking_id);
                    $p->update(['payment_method' => 'CASH']);
                });

            // Phase 33.3: a GCash / Maya fare still unpaid at drop-off was paid to the driver in cash.
            Payment::whereIn('booking_id', $completed->pluck('id'))->whereIn('payment_method', ['GCASH', 'MAYA'])->where('status', 'PENDING')
                ->get()->each->update(['payment_method' => 'CASH']);

            // The driver collected cash fares in hand.
            Payment::whereIn('booking_id', $completed->pluck('id'))->where('payment_method', 'CASH')->where('status', 'PENDING')
                ->get()->each->update(['status' => 'PAID', 'paid_at' => now()]);

            if ($gross <= 0) {
                return null;   // nobody rode (for example every passenger was a no-show)
            }

            $rate = self::commissionRate(DB::table('todas')->where('id', $trip->toda_id)->value('lgu_municipality'));
            $commission = round($gross * $rate, 2);

            $record = CommissionRecord::create([
                'trip_id' => $trip->id, 'driver_id' => $trip->driver_id,
                'gross_fare' => $gross, 'commission_rate' => $rate, 'commission_amount' => $commission,
            ]);

            $wallet = $this->lockedWallet($trip->driver_id);
            $wallet->balance = round((float) $wallet->balance - $commission, 2);
            if ($wallet->balance < 0) {
                $wallet->is_locked = true;
            }
            $wallet->save();

            WalletTransaction::create([
                'wallet_id' => $wallet->id,
                'amount' => -$commission,
                'type' => 'COMMISSION_DEDUCTION',
                'source' => 'SYSTEM',
                'reference_id' => $trip->id,
                'description' => sprintf('%d%% commission on ₱%s trip', (int) round($rate * 100), number_format($gross, 2)),
            ]);

            // Phase 33.3 and 45.7: fares paid online or with Pitaka reached iPasada, not the driver:
            // they go to the driver's wallet.
            $online = round((float) Payment::whereIn('booking_id', $completed->pluck('id'))->whereIn('payment_method', ['GCASH', 'MAYA', 'PITAKA'])
                ->where('status', 'PAID')->sum('amount'), 2);
            if ($online > 0) {
                $wallet->balance = round((float) $wallet->balance + $online, 2);
                $wallet->is_locked = $wallet->balance < 0;
                $wallet->save();
                WalletTransaction::create([
                    'wallet_id' => $wallet->id, 'amount' => $online, 'type' => 'TRIP_PAYOUT', 'source' => 'SYSTEM',
                    'reference_id' => $trip->id, 'description' => 'Fares paid by GCash / Maya / Pitaka: ₱'.number_format($online, 2),
                ]);
            }

            $this->logger->log('trip_settled', $trip, null, [
                'gross_fare' => $gross, 'commission' => $commission, 'wallet_balance' => (float) $wallet->balance, 'wallet_locked' => $wallet->is_locked,
            ]);

            return $record;
        });
    }

    /**
     * Credits a driver's wallet (GCash / Maya after the webhook, or TODA cash-in) and unlocks
     * it once the balance is back at ₱0.00 or more. A provider reference is credited once.
     *
     * @return array{wallet: DriverWallet, transaction: WalletTransaction, duplicate: bool}
     */
    public function topUpWallet(string $driverId, float $amount, string $source, ?string $referenceNumber = null, ?string $creditedBy = null): array
    {
        if (! in_array($source, self::TOP_UP_SOURCES, true)) {
            throw new \InvalidArgumentException("Unknown top-up source {$source}.");
        }
        if ($amount <= 0) {
            throw new \InvalidArgumentException('A top-up must be more than ₱0.00.');
        }

        $external = $referenceNumber ? $source.':'.$referenceNumber : null;
        if ($external && ($done = WalletTransaction::with('wallet')->where('external_reference', $external)->first())) {
            return ['wallet' => $done->wallet, 'transaction' => $done, 'duplicate' => true];
        }

        try {
            [$wallet, $tx] = DB::transaction(function () use ($driverId, $amount, $source, $external, $referenceNumber, $creditedBy) {
                $wallet = $this->lockedWallet($driverId);
                $wallet->balance = round((float) $wallet->balance + $amount, 2);
                if ($wallet->balance >= 0) {
                    $wallet->is_locked = false;
                }
                $wallet->save();

                $tx = WalletTransaction::create([
                    'wallet_id' => $wallet->id,
                    'amount' => round($amount, 2),
                    'type' => 'TOP_UP',
                    'source' => $source,
                    'reference_id' => $creditedBy,
                    'external_reference' => $external,
                    'description' => match ($source) {
                        'TODA_CASH' => 'TODA cash-in',
                        'GCASH' => 'GCash top-up',
                        'MAYA' => 'Maya top-up',
                    }.($referenceNumber ? " · ref {$referenceNumber}" : ''),
                ]);

                return [$wallet, $tx];
            });
        } catch (UniqueConstraintViolationException) {
            // Two webhooks with the same reference at once: the other one already credited it.
            $done = WalletTransaction::with('wallet')->where('external_reference', $external)->firstOrFail();

            return ['wallet' => $done->wallet, 'transaction' => $done, 'duplicate' => true];
        }

        $this->logger->log('wallet_top_up', $wallet, null, [
            'amount' => round($amount, 2), 'source' => $source, 'reference' => $referenceNumber, 'balance' => (float) $wallet->balance, 'unlocked' => ! $wallet->is_locked,
        ]);

        return ['wallet' => $wallet, 'transaction' => $tx, 'duplicate' => false];
    }

    /**
     * A TODA President's in-person cash-in (VULN-006). Same as topUpWallet(), but capped over the
     * last 24 hours per driver and per president (config/operations.php toda_cash_in), so a
     * misused or stolen president account cannot mint unlimited wallet credit. The president's
     * user row and the driver's wallet are locked first, so two cash-ins at once cannot both
     * slip under a limit.
     *
     * @return array{wallet: DriverWallet, transaction: WalletTransaction, duplicate?: bool}
     *
     * @throws ValidationException when a limit would be passed (shown under "amount")
     */
    public function todaCashIn(string $driverId, float $amount, User $president, ?string $reference = null): array
    {
        return DB::transaction(function () use ($driverId, $amount, $president, $reference) {
            User::whereKey($president->id)->lockForUpdate()->first();
            $wallet = $this->lockedWallet($driverId);

            $since = now()->subDay();
            $cashIns = WalletTransaction::where('source', 'TODA_CASH')->where('type', 'TOP_UP')->where('created_at', '>=', $since);
            $driverLimit = (float) config('operations.toda_cash_in.driver_daily_limit');
            $presidentLimit = (float) config('operations.toda_cash_in.president_daily_limit');
            $driverTotal = (float) (clone $cashIns)->where('wallet_id', $wallet->id)->sum('amount');
            $presidentTotal = (float) (clone $cashIns)->where('reference_id', $president->id)->sum('amount');

            if ($driverTotal + $amount > $driverLimit) {
                throw ValidationException::withMessages(['amount' => 'This driver can get at most ₱'.number_format($driverLimit, 2).' in TODA cash-ins in 24 hours. ₱'.number_format(max(0, $driverLimit - $driverTotal), 2).' is left.']);
            }
            if ($presidentTotal + $amount > $presidentLimit) {
                throw ValidationException::withMessages(['amount' => 'You can credit at most ₱'.number_format($presidentLimit, 2).' in cash-ins in 24 hours. ₱'.number_format(max(0, $presidentLimit - $presidentTotal), 2).' is left. Ask an admin if more is needed.']);
            }

            $result = $this->topUpWallet($driverId, $amount, 'TODA_CASH', null, $president->id);
            if (filled($reference)) {
                $result['transaction']->update(['description' => 'TODA cash-in · ref '.$reference]);
            }

            return $result;
        });
    }

    private function lockedWallet(string $driverId): DriverWallet
    {
        $wallet = DriverWallet::firstOrCreate(['driver_id' => $driverId], ['balance' => 0, 'is_locked' => false]);

        return DriverWallet::whereKey($wallet->id)->lockForUpdate()->first();
    }
}
