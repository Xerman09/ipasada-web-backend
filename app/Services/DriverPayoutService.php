<?php

namespace App\Services;

use App\Models\DriverPayout;
use App\Models\DriverPayoutLine;
use App\Models\DriverPayoutSend;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\FraudFlag;
use App\Models\SystemConfiguration;
use App\Models\Toda;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Support\Text;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 45.8: the weekly cash payout of fares passengers paid to iPasada (Pitaka, GCash, Maya).
 *
 * Every Monday (Philippine time) a list is made for the week that ended on Sunday. A driver is
 * owed that week's fares plus what was not claimed before, but never more than the wallet holds,
 * so unpaid commission comes off first. Top-ups and bonuses alone are never paid out. An admin
 * approves the list and sends each TODA its cash; the president marks each driver paid, which
 * takes the money out of the wallet once; the driver confirms, or says it was not received.
 */
class DriverPayoutService
{
    public const SWITCH = 'DRIVER_PAYOUT_ENABLED';

    public const TZ = 'Asia/Manila';

    public function __construct(
        private readonly ActivityLoggerService $logger,
        private readonly PushNotificationService $push,
    ) {}

    public static function enabled(): bool
    {
        return SystemConfiguration::where('key', self::SWITCH)->value('value') === '1';
    }

    /** Makes the list for the week that ended last Sunday. Null when off or already made. */
    public function prepare(?CarbonImmutable $now = null): ?DriverPayout
    {
        if (! self::enabled()) {
            return null;
        }
        $now = ($now ?? CarbonImmutable::now())->setTimezone(self::TZ);
        $to = $now->startOfWeek(CarbonImmutable::MONDAY)->subDay();   // Sunday
        $last = DriverPayout::orderByDesc('period_to')->first();
        if ($last && $last->period_to->toDateString() >= $to->toDateString()) {
            return null;
        }
        // Continues from the last list, so no fare is skipped when a week was missed.
        $from = $last ? CarbonImmutable::parse($last->period_to->toDateString(), self::TZ)->addDay() : $to->startOfWeek(CarbonImmutable::MONDAY);

        try {
            return DB::transaction(function () use ($from, $to) {
                $payout = DriverPayout::create(['period_from' => $from->toDateString(), 'period_to' => $to->toDateString()]);
                $fares = $this->fares($from, $to->addDay());

                $carried = [];
                foreach (DriverPayoutLine::whereIn('status', ['READY', 'HELD'])->lockForUpdate()->get() as $old) {
                    $carried[$old->driver_id] = round(($carried[$old->driver_id] ?? 0) + (float) $old->amount, 2);
                    $old->update(['status' => 'CARRIED']);
                }

                $drivers = $fares->keys()->merge(array_keys($carried))->unique()->values();
                $balances = DriverWallet::whereIn('driver_id', $drivers)->pluck('balance', 'driver_id');
                $todas = DriverTodaMembership::whereIn('driver_id', $drivers)->where('is_active', true)->whereNotNull('approved_at')->pluck('toda_id', 'driver_id');
                foreach ($drivers as $id) {
                    $earned = round((float) ($fares[$id] ?? 0), 2);
                    $amount = round(min($earned + ($carried[$id] ?? 0), (float) ($balances[$id] ?? 0)), 2);
                    if ($amount <= 0) {
                        continue;   // commission used it all
                    }
                    $hold = $this->holdReason($id, $todas[$id] ?? null);
                    DriverPayoutLine::create(['payout_id' => $payout->id, 'driver_id' => $id, 'toda_id' => $todas[$id] ?? null,
                        'fares' => $earned, 'carried' => $carried[$id] ?? 0, 'amount' => $amount,
                        'status' => $hold ? 'HELD' : 'READY', 'hold_reason' => $hold]);
                }
                $this->logger->log('driver_payout_listed', $payout, null, ['drivers' => $payout->lines()->count(), 'total' => (float) $payout->lines()->sum('amount')]);

                return $payout;
            });
        } catch (UniqueConstraintViolationException) {
            return null;   // made at the same moment by another server
        }
    }

    public function approve(DriverPayout $payout, User $admin): void
    {
        DB::transaction(function () use ($payout, $admin) {
            $row = DriverPayout::whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'DRAFT') {
                throw new \DomainException('This list was already approved.');
            }
            $row->update(['status' => 'APPROVED', 'approved_by' => $admin->id, 'approved_at' => now()]);
            $this->logger->log('driver_payout_approved', $row, null, ['total' => (float) $row->lines()->where('status', 'READY')->sum('amount')]);
        });
    }

    /** Payout cash the TODA has been sent and has not handed out yet. */
    public function cashAt(string $todaId): float
    {
        return round((float) DriverPayoutSend::where('toda_id', $todaId)->sum('amount')
            - (float) DriverPayoutLine::where('toda_id', $todaId)->whereIn('status', ['PAID', 'CONFIRMED', 'DISPUTED'])->sum('amount'), 2);
    }

    /** What still has to be sent so the TODA can pay every driver on its list. */
    public function stillToSend(string $todaId): float
    {
        return round(max(0, (float) DriverPayoutLine::where('toda_id', $todaId)->where('status', 'READY')->sum('amount') - $this->cashAt($todaId)), 2);
    }

    /** Records that the TODA got its cash. $amount is what the admin saw; it has to be right still. */
    public function send(DriverPayout $payout, Toda $toda, User $admin, float $amount, ?string $reference): DriverPayoutSend
    {
        [$send, $lines] = DB::transaction(function () use ($payout, $toda, $admin, $amount, $reference) {
            Toda::whereKey($toda->id)->lockForUpdate()->first();   // one send at a time per TODA
            $this->assertApproved($payout);
            $due = $this->stillToSend($toda->id);
            if ($due <= 0 || abs($due - $amount) > 0.004) {
                throw new \DomainException($due <= 0 ? 'This TODA already has its cash.' : 'The amount changed to ₱'.number_format($due, 2).'. Check the list, then try again.');
            }
            $send = DriverPayoutSend::create(['payout_id' => $payout->id, 'toda_id' => $toda->id, 'amount' => $due, 'reference' => $reference, 'sent_by' => $admin->id]);
            $this->logger->log('driver_payout_sent', $send, null, ['toda_id' => $toda->id, 'amount' => $due, 'reference' => $reference]);

            return [$send, DriverPayoutLine::with('driver')->where('payout_id', $payout->id)->where('toda_id', $toda->id)->where('status', 'READY')->get()];
        });
        foreach ($lines as $line) {
            $this->tell($line, Text::msg('Payout ready'), Text::msg('Your payout of {amount} is at your TODA. Collect it in cash from your president.'));
        }

        return $send;
    }

    /** What the president can hand over now: commission charged since the list was made comes off. */
    public function payable(DriverPayoutLine $line, ?DriverWallet $wallet = null): float
    {
        $wallet ??= DriverWallet::where('driver_id', $line->driver_id)->first();

        return round(max(0, min((float) $line->amount, (float) ($wallet->balance ?? 0))), 2);
    }

    /** The president handed over the cash. Takes it out of the wallet, once. */
    public function markPaid(DriverPayoutLine $line, User $president, float $amount): DriverPayoutLine
    {
        $line = DB::transaction(function () use ($line, $president, $amount) {
            Toda::whereKey($line->toda_id)->lockForUpdate()->first();
            $row = DriverPayoutLine::whereKey($line->id)->lockForUpdate()->firstOrFail();
            if (! $row->toda_id || $row->toda_id !== $president->toda_id) {
                throw new \DomainException('This driver is not on your TODA’s list.');
            }
            if ($row->status !== 'READY') {
                throw new \DomainException($row->status === 'HELD' ? 'This payout is on hold. Contact iPasada.' : 'This payout was already marked.');
            }
            $this->assertApproved($row->payout);
            $wallet = DriverWallet::where('driver_id', $row->driver_id)->lockForUpdate()->firstOrFail();
            $payable = $this->payable($row, $wallet);
            if ($payable <= 0) {
                throw new \DomainException('Commission has used up this driver’s wallet, so there is nothing to pay now.');
            }
            if (abs($payable - $amount) > 0.004) {
                throw new \DomainException('The amount changed to ₱'.number_format($payable, 2).' because of commission since Monday. Pay that amount.');
            }
            if ($payable > $this->cashAt($row->toda_id) + 0.004) {
                throw new \DomainException('iPasada has not sent this cash to your TODA yet.');
            }

            $wallet->update(['balance' => round((float) $wallet->balance - $payable, 2)]);
            WalletTransaction::create(['wallet_id' => $wallet->id, 'amount' => -$payable, 'type' => 'CASH_PAYOUT', 'source' => 'SYSTEM', 'reference_id' => $row->id,
                'external_reference' => "PAYOUT:{$row->id}:{$row->attempt}", 'description' => 'Paid in cash by your TODA · '.$row->payout->period()]);
            $row->update(['status' => 'PAID', 'amount' => $payable, 'paid_by' => $president->id, 'paid_at' => now()]);
            $this->logger->log('driver_payout_paid', $row, null, ['amount' => $payable, 'wallet_balance' => (float) $wallet->balance]);

            return $row;
        });
        $this->tell($line, Text::msg('Did you get your payout?'), Text::msg('Your TODA says it paid you {amount} in cash. Open the app to confirm.'));

        return $line;
    }

    /** The driver answers: received (true) or not received (false, with a note). */
    public function answer(DriverPayoutLine $line, bool $received, ?string $note = null): DriverPayoutLine
    {
        return DB::transaction(function () use ($line, $received, $note) {
            $row = DriverPayoutLine::whereKey($line->id)->lockForUpdate()->firstOrFail();
            if ($received ? $row->status === 'CONFIRMED' : $row->status === 'DISPUTED') {
                return $row;
            }
            // A driver who first said "not received" can still confirm once the cash arrives.
            if ($row->status !== 'PAID' && ! ($received && $row->status === 'DISPUTED')) {
                throw new \DomainException('This payout is not waiting for your answer.');
            }
            $row->update($received ? ['status' => 'CONFIRMED', 'confirmed_at' => now()] : ['status' => 'DISPUTED', 'dispute_note' => $note]);
            $this->logger->log($received ? 'driver_payout_confirmed' : 'driver_payout_disputed', $row, null, ['amount' => (float) $row->amount, 'note' => $note]);

            return $row;
        });
    }

    /** An admin settles a dispute: the cash was handed over after all, or it goes back to be paid. */
    public function resolve(DriverPayoutLine $line, bool $wasPaid, string $note): void
    {
        $line = DB::transaction(function () use ($line, $wasPaid, $note) {
            $row = DriverPayoutLine::whereKey($line->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'DISPUTED') {
                throw new \DomainException('This payout is not disputed any more.');
            }
            if ($wasPaid) {
                $row->update(['status' => 'CONFIRMED', 'confirmed_at' => now(), 'resolution' => $note]);
            } else {
                $wallet = DriverWallet::where('driver_id', $row->driver_id)->lockForUpdate()->firstOrFail();
                $balance = round((float) $wallet->balance + (float) $row->amount, 2);
                $wallet->update(['balance' => $balance, 'is_locked' => $balance < 0]);
                WalletTransaction::create(['wallet_id' => $wallet->id, 'amount' => $row->amount, 'type' => 'ADJUSTMENT', 'source' => 'SYSTEM', 'reference_id' => $row->id,
                    'external_reference' => "PAYOUT_BACK:{$row->id}:{$row->attempt}", 'description' => 'Payout not received, put back · '.$row->payout->period()]);
                $row->update(['status' => 'READY', 'attempt' => $row->attempt + 1, 'paid_by' => null, 'paid_at' => null, 'resolution' => $note]);
            }
            $this->logger->log('driver_payout_resolved', $row, null, ['was_paid' => $wasPaid, 'note' => $note]);

            return $row;
        });
        $wasPaid
            ? $this->tell($line, Text::msg('Payout checked'), Text::msg('iPasada checked your {amount} payout with your TODA: it was paid.'))
            : $this->tell($line, Text::msg('Payout checked'), Text::msg('Your {amount} payout was put back in your wallet. Your TODA will pay it again.'));
    }

    /** An admin reviewed the hold and lets the driver be paid. */
    public function release(DriverPayoutLine $line, string $note): void
    {
        DB::transaction(function () use ($line, $note) {
            $row = DriverPayoutLine::whereKey($line->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'HELD') {
                throw new \DomainException('This payout is not on hold any more.');
            }
            $toda = $row->toda_id ?? DriverTodaMembership::where('driver_id', $row->driver_id)->where('is_active', true)->whereNotNull('approved_at')->value('toda_id');
            if (! $toda) {
                throw new \DomainException('This driver is in no TODA, so nobody can hand over the cash.');
            }
            $row->update(['status' => 'READY', 'toda_id' => $toda, 'resolution' => $note]);
            $this->logger->log('driver_payout_released', $row, null, ['reason' => $row->hold_reason, 'note' => $note]);
        });
    }

    /** The rider app's payout screen. */
    public function summary(User $driver): array
    {
        $now = CarbonImmutable::now(self::TZ);
        $last = DriverPayout::orderByDesc('period_to')->first();
        $from = $last ? CarbonImmutable::parse($last->period_to->toDateString(), self::TZ)->addDay() : $now->startOfWeek(CarbonImmutable::MONDAY);
        $lines = DriverPayoutLine::with('payout')->where('driver_id', $driver->id)->where('status', '!=', 'CARRIED')
            ->whereHas('payout', fn ($q) => $q->where('status', 'APPROVED'))->latest()->limit(20)->get();
        $wallet = DriverWallet::where('driver_id', $driver->id)->first();
        $unpaid = (float) DriverPayoutLine::where('driver_id', $driver->id)->whereIn('status', ['READY', 'HELD'])->sum('amount');
        $new = (float) ($this->fares($from, $now->addSecond(), $driver->id)[$driver->id] ?? 0);

        return [
            'enabled' => self::enabled(),
            // This week's fares so far, less commission the wallet owes, paid next Monday.
            'next' => ['amount' => round(max(0, min($new, (float) ($wallet->balance ?? 0) - $unpaid)), 2),
                'date' => $now->startOfWeek(CarbonImmutable::MONDAY)->addWeek()->toDateString()],
            'payouts' => $lines->map(fn (DriverPayoutLine $l) => [
                'id' => $l->id, 'status' => $l->status,
                'amount' => $l->status === 'READY' ? $this->payable($l, $wallet) : (float) $l->amount,
                'fares' => (float) $l->fares, 'carried' => (float) $l->carried,
                'period_from' => $l->payout->period_from->toDateString(), 'period_to' => $l->payout->period_to->toDateString(),
                'at_toda' => $l->status === 'READY' && $l->toda_id !== null && $this->cashAt($l->toda_id) > 0,
                'paid_at' => $l->paid_at?->toIso8601String(), 'dispute_note' => $l->dispute_note,
            ])->all(),
        ];
    }

    /**
     * Fares credited to drivers' wallets from $from up to (not including) $until.
     *
     * @return Collection<string, string> pesos by driver id
     */
    private function fares(CarbonImmutable $from, CarbonImmutable $until, ?string $driverId = null): Collection
    {
        $app = config('app.timezone');

        return WalletTransaction::query()->join('driver_wallets', 'driver_wallets.id', '=', 'wallet_transactions.wallet_id')
            ->where('wallet_transactions.type', 'TRIP_PAYOUT')
            ->where('wallet_transactions.created_at', '>=', $from->setTimezone($app))->where('wallet_transactions.created_at', '<', $until->setTimezone($app))
            ->when($driverId, fn ($q) => $q->where('driver_wallets.driver_id', $driverId))
            ->groupBy('driver_wallets.driver_id')->selectRaw('driver_wallets.driver_id, SUM(wallet_transactions.amount) as total')
            ->toBase()->pluck('total', 'driver_id');
    }

    private function holdReason(string $driverId, ?string $todaId): ?string
    {
        $flag = FraudFlag::where('status', 'OPEN')->where(fn ($q) => $q->where('user_id', $driverId)->orWhere('related_user_id', $driverId))->latest()->first();
        if ($flag) {
            return 'Open fraud flag: '.(FraudFlag::LABELS[$flag->type] ?? $flag->type);
        }

        return $todaId ? null : 'Not in a TODA';
    }

    private function assertApproved(DriverPayout $payout): void
    {
        if ($payout->fresh()->status !== 'APPROVED') {
            throw new \DomainException('An admin has to approve this list first.');
        }
    }

    private function tell(DriverPayoutLine $line, string $title, string $body): void
    {
        $driver = $line->driver;
        if ($driver) {
            rescue(fn () => $this->push->send($driver, Text::for($driver, $title), Text::for($driver, $body, ['amount' => '₱'.number_format((float) $line->amount, 2)]), ['type' => 'PAYOUT']));
        }
    }
}
