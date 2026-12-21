<?php

namespace App\Services;

use App\Exceptions\PitakaException;
use App\Models\Booking;
use App\Models\FraudFlag;
use App\Models\GatewayPayment;
use App\Models\PassengerWallet;
use App\Models\PassengerWalletEntry;
use App\Models\PassengerWalletHold;
use App\Models\Payment;
use App\Models\PitakaTopup;
use App\Models\SystemConfiguration;
use App\Models\User;
use App\Services\Payments\GatewayPaymentService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Phase 45: Pitaka, the passenger wallet (docs/PITAKA.md). Money comes in by top-up, refund or
 * credit from iPasada, and goes out only as iPasada fares: never cashed out, sent to a bank or
 * e-wallet, or sent to another user.
 *
 * Every change locks the wallet row first and writes one entry. When a driver's wallet is also
 * changed, the passenger wallet is always locked before it, so two changes cannot deadlock.
 */
class PitakaService
{
    /** Pitaka screen and paying with it. Off by default. */
    public const SWITCH = 'PITAKA_ENABLED';

    /** Topping up by GCash or Maya. Stays off until a lawyer confirms no BSP license is needed. */
    public const TOPUP_SWITCH = 'PITAKA_TOPUP_ENABLED';

    /** Phase 45.10: this many top-ups in a day, or refunds in 7 days, is unusual enough to look at. */
    public const MANY_TOPUPS = 5;

    public const MANY_REFUNDS = 3;

    public const MONEY_IN = ['TOP_UP', 'REFUND', 'CREDIT'];

    /** Minutes an unpaid top-up still counts against the limits (an open checkout). */
    private const PENDING_MINUTES = 60;

    public function __construct(private readonly ActivityLoggerService $logger) {}

    public static function enabled(): bool
    {
        return SystemConfiguration::where('key', self::SWITCH)->value('value') === '1';
    }

    public static function topupEnabled(): bool
    {
        return self::enabled() && SystemConfiguration::where('key', self::TOPUP_SWITCH)->value('value') === '1';
    }

    /** The amounts a passenger can top up (PITAKA_TOPUP_AMOUNTS). */
    public static function topupAmounts(): array
    {
        $list = (string) SystemConfiguration::where('key', 'PITAKA_TOPUP_AMOUNTS')->value('value');
        $amounts = collect(explode(',', $list))->map(fn ($a) => (int) trim($a))->filter(fn ($a) => $a > 0)->unique()->sort()->values()->all();

        return $amounts ?: [50, 100, 200, 500];
    }

    /** The most a Pitaka may hold (PITAKA_MAX_BALANCE). */
    public static function maxBalance(): float
    {
        return (float) (SystemConfiguration::where('key', 'PITAKA_MAX_BALANCE')->value('value') ?: 10000);
    }

    /** The most one passenger may top up in a day, Philippine time (PITAKA_DAILY_TOPUP_LIMIT). */
    public static function dailyTopupLimit(): float
    {
        return (float) (SystemConfiguration::where('key', 'PITAKA_DAILY_TOPUP_LIMIT')->value('value') ?: 5000);
    }

    /** The passenger's wallet, made on first use. */
    public function wallet(User|string $passenger): PassengerWallet
    {
        $id = $passenger instanceof User ? $passenger->id : $passenger;

        try {
            return PassengerWallet::firstOrCreate(['passenger_id' => $id]);
        } catch (UniqueConstraintViolationException) {
            return PassengerWallet::where('passenger_id', $id)->firstOrFail();   // made at the same moment
        }
    }

    /** The wallet, locked for the rest of the open transaction. */
    public function lockedWallet(User|string $passenger): PassengerWallet
    {
        return PassengerWallet::whereKey($this->wallet($passenger)->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Adds money: a top-up, a refund or a credit from iPasada. A given external reference is
     * credited once; asking again returns the first entry with duplicate = true.
     *
     * @return array{entry: PassengerWalletEntry, duplicate: bool}
     */
    public function credit(string $passengerId, float $amount, string $type, string $description, ?Model $reference = null, ?string $externalRef = null, ?string $byUserId = null): array
    {
        $amount = round($amount, 2);
        if (! in_array($type, self::MONEY_IN, true) || $amount <= 0) {
            throw new \InvalidArgumentException('Pitaka credits must be a top-up, refund or credit of more than ₱0.00.');
        }
        if ($externalRef && ($done = PassengerWalletEntry::where('external_reference', $externalRef)->first())) {
            return ['entry' => $done, 'duplicate' => true];
        }

        try {
            $entry = DB::transaction(fn () => $this->write($this->lockedWallet($passengerId), $amount, $type, $description, $reference, $externalRef, $byUserId));
        } catch (UniqueConstraintViolationException) {
            return ['entry' => PassengerWalletEntry::where('external_reference', $externalRef)->firstOrFail(), 'duplicate' => true];
        }
        $this->logger->log('pitaka_credit', $entry->wallet, null, ['type' => $type, 'amount' => $amount, 'balance' => (float) $entry->balance_after]);

        return ['entry' => $entry, 'duplicate' => false];
    }

    /** Takes money out by an approved admin adjustment, never below what is free to spend. */
    public function debit(string $passengerId, float $amount, string $description, ?Model $reference = null, ?string $byUserId = null): PassengerWalletEntry
    {
        $amount = round($amount, 2);

        return DB::transaction(function () use ($passengerId, $amount, $description, $reference, $byUserId) {
            $wallet = $this->lockedWallet($passengerId);
            if ($amount <= 0 || $amount > $wallet->available() + 0.001) {
                throw new PitakaException(PitakaException::SHORT, 'Only ₱'.number_format($wallet->available(), 2).' of this Pitaka can be taken out now.');
            }

            return $this->write($wallet, -$amount, 'DEBIT', $description, $reference, null, $byUserId);
        });
    }

    /**
     * Sets a ride's fare aside. Call inside the transaction that creates the booking, so a
     * booking never exists without its hold. Throws PitakaException when Pitaka is off, frozen or short.
     */
    public function hold(Booking $booking, float $amount): PassengerWalletHold
    {
        if (! self::enabled()) {
            throw new PitakaException(PitakaException::OFF, 'Pitaka is not available yet. Pick another way to pay.');
        }
        $amount = round($amount, 2);
        $wallet = $this->lockedWallet($booking->passenger_id);
        if ($wallet->is_frozen) {
            throw new PitakaException(PitakaException::FROZEN, 'Your Pitaka is on hold. Pick another way to pay, or contact support.');
        }
        if ($amount > $wallet->available() + 0.001) {
            throw new PitakaException(PitakaException::SHORT, 'Your Pitaka has ₱'.number_format($wallet->available(), 2).'. Top up, or pick another way to pay.');
        }
        $wallet->update(['held' => round((float) $wallet->held + $amount, 2)]);

        return PassengerWalletHold::create(['wallet_id' => $wallet->id, 'booking_id' => $booking->id, 'amount' => $amount]);
    }

    /** Gives a held fare back (the ride was cancelled, not taken, or paid another way). Safe to call twice. */
    public function release(Booking|string $booking): void
    {
        $bookingId = $booking instanceof Booking ? $booking->id : $booking;
        DB::transaction(function () use ($bookingId) {
            $walletId = PassengerWalletHold::where('booking_id', $bookingId)->value('wallet_id');
            if (! $walletId) {
                return;
            }
            $wallet = PassengerWallet::whereKey($walletId)->lockForUpdate()->firstOrFail();
            $hold = PassengerWalletHold::where('booking_id', $bookingId)->lockForUpdate()->first();
            if ($hold->status !== 'HELD') {
                return;
            }
            $wallet->update(['held' => max(0, round((float) $wallet->held - (float) $hold->amount, 2))]);
            $hold->update(['status' => 'RELEASED']);
        });
    }

    /**
     * Takes the fare at drop-off: at most what was held; anything over is paid in cash. Returns
     * the pesos taken (0 when nothing was held). Safe to call twice.
     */
    public function capture(Booking $booking, float $fare): float
    {
        return DB::transaction(function () use ($booking, $fare) {
            $walletId = PassengerWalletHold::where('booking_id', $booking->id)->value('wallet_id');
            if (! $walletId) {
                return 0.0;
            }
            $wallet = PassengerWallet::whereKey($walletId)->lockForUpdate()->firstOrFail();
            $hold = PassengerWalletHold::where('booking_id', $booking->id)->lockForUpdate()->first();
            if ($hold->status !== 'HELD') {
                return (float) ($hold->captured_amount ?? 0);
            }
            $take = round(max(0.0, min((float) $hold->amount, $fare)), 2);
            $wallet->held = max(0, round((float) $wallet->held - (float) $hold->amount, 2));
            $wallet->save();
            $entry = $take > 0
                ? $this->write($wallet, -$take, 'RIDE_FARE', 'Ride fare · '.strtoupper(substr($booking->id, 0, 8)), $booking)
                : null;
            $hold->update(['status' => 'CAPTURED', 'captured_amount' => $take, 'entry_id' => $entry?->id]);

            return $take;
        });
    }

    /**
     * Opens a GCash / Maya checkout for a top-up. Refused when top-up is off, the wallet is frozen,
     * the amount is not one of the set amounts, or a limit would be passed. Throws GatewayError
     * when the gateway does not answer.
     *
     * @return array{topup: PitakaTopup, checkout_url: ?string}
     */
    public function startTopup(User $passenger, int $amount, string $method): array
    {
        if (! self::topupEnabled() || ! app(GatewayPaymentService::class)->enabled()) {
            throw new PitakaException(PitakaException::OFF, 'Topping up Pitaka is not available yet.');
        }
        if (! in_array($amount, self::topupAmounts(), true)) {
            throw new PitakaException(PitakaException::NOT_ALLOWED, 'Pick one of the amounts shown.');
        }

        $topup = DB::transaction(function () use ($passenger, $amount, $method) {
            $wallet = $this->lockedWallet($passenger);   // one top-up at a time per passenger
            if ($wallet->is_frozen) {
                throw new PitakaException(PitakaException::FROZEN, 'Your Pitaka is on hold. Contact support.');
            }
            $pending = (float) PitakaTopup::where('passenger_id', $passenger->id)->where('status', 'PENDING')
                ->where('created_at', '>=', now()->subMinutes(self::PENDING_MINUTES))->sum('amount');
            if ((float) $wallet->balance + $pending + $amount > self::maxBalance() + 0.001) {
                throw new PitakaException(PitakaException::LIMIT, 'Pitaka can hold at most ₱'.number_format(self::maxBalance()).'. Pick a smaller amount.');
            }
            $today = (float) PitakaTopup::where('passenger_id', $passenger->id)
                ->where(fn ($q) => $q->where('status', 'PAID')->orWhere(fn ($q) => $q->where('status', 'PENDING')->where('created_at', '>=', now()->subMinutes(self::PENDING_MINUTES))))
                ->where('created_at', '>=', now()->timezone('Asia/Manila')->startOfDay()->timezone(config('app.timezone')))->sum('amount');
            if ($today + $amount > self::dailyTopupLimit() + 0.001) {
                throw new PitakaException(PitakaException::LIMIT, 'You can top up at most ₱'.number_format(self::dailyTopupLimit()).' a day. ₱'.number_format(max(0, self::dailyTopupLimit() - $today)).' is left today.');
            }

            return PitakaTopup::create(['passenger_id' => $passenger->id, 'amount' => $amount, 'method' => $method, 'status' => 'PENDING']);
        });

        try {
            $row = app(GatewayPaymentService::class)->start($topup, GatewayPayment::PITAKA_TOPUP, $method, $amount, 'iPasada Pitaka top-up');
        } catch (\Throwable $e) {
            $topup->update(['status' => 'FAILED']);
            throw $e;
        }
        $this->logger->log('pitaka_topup_started', $topup, null, ['amount' => $amount, 'method' => $method]);

        return ['topup' => $topup, 'checkout_url' => $row->checkout_url];
    }

    /**
     * The gateway confirmed a top-up: credit it, once. A payment the gateway took is always
     * credited, even over the limit; that raises a fraud flag for an admin instead.
     */
    public function creditTopup(PitakaTopup $topup, GatewayPayment $payment): void
    {
        $topup = PitakaTopup::whereKey($topup->id)->lockForUpdate()->firstOrFail();
        if ($topup->status === 'PAID') {
            return;
        }
        $topup->update(['status' => 'PAID', 'paid_at' => now()]);
        $label = $payment->method === 'MAYA' ? 'Maya' : 'GCash';
        $entry = $this->credit($topup->passenger_id, (float) $topup->amount, 'TOP_UP', "{$label} top-up", $topup, 'PITAKA_TOPUP:'.$topup->id)['entry'];

        if ((float) $entry->balance_after > self::maxBalance() + 0.001) {
            $this->flag($topup->passenger_id, 'over-max:'.$topup->id, ['issue' => 'OVER_MAX_BALANCE', 'balance' => (float) $entry->balance_after, 'limit' => self::maxBalance(), 'topup_id' => $topup->id]);
        }
    }

    /** Phase 45.9: stops (or allows again) topping up and paying. Fares already held still go through. */
    public function setFrozen(User $passenger, bool $frozen, User $admin, string $reason): void
    {
        DB::transaction(function () use ($passenger, $frozen, $admin, $reason) {
            $wallet = $this->lockedWallet($passenger);
            $wallet->update($frozen
                ? ['is_frozen' => true, 'frozen_reason' => $reason, 'frozen_at' => now(), 'frozen_by' => $admin->id]
                : ['is_frozen' => false, 'frozen_reason' => null, 'frozen_at' => null, 'frozen_by' => null]);
            $this->logger->log($frozen ? 'pitaka_frozen' : 'pitaka_unfrozen', $wallet, null, ['reason' => $reason]);
        });
    }

    /** The passenger deleted their account: what is left is given up, with its own entry. */
    public function forfeit(User $passenger): float
    {
        return DB::transaction(function () use ($passenger) {
            if (! PassengerWallet::where('passenger_id', $passenger->id)->exists()) {
                return 0.0;
            }
            $wallet = $this->lockedWallet($passenger);
            $left = $wallet->available();
            if ($left > 0) {
                $this->write($wallet, -$left, 'FORFEIT', 'Account deleted', null);
            }

            return max(0.0, $left);
        });
    }

    /**
     * Phase 45.10, daily: every wallet must equal the sum of its entries and its open holds, every
     * top-up the gateway took must be credited, and unusual use is flagged. (Top-ups against the
     * gateway's own list are matched by PaymentMatchService.)
     *
     * @return array{wallets: int, issues: int}
     */
    public function checkBooks(CarbonInterface $day): array
    {
        $issues = 0;
        $from = $day->copy()->startOfDay()->timezone(config('app.timezone'));
        $to = $day->copy()->endOfDay()->timezone(config('app.timezone'));
        $flag = function (string $passengerId, string $key, array $evidence) use (&$issues) {
            $issues++;
            $this->flag($passengerId, $key, $evidence);
        };

        PassengerWallet::select('id')->chunkById(200, function ($wallets) use ($flag) {
            foreach ($wallets as $row) {
                DB::transaction(function () use ($row, $flag) {
                    $w = PassengerWallet::whereKey($row->id)->lockForUpdate()->first();   // not while money moves
                    $entries = round((float) $w->entries()->sum('amount'), 2);
                    $holds = round((float) $w->holds()->where('status', 'HELD')->sum('amount'), 2);
                    if (abs($entries - (float) $w->balance) > 0.004 || abs($holds - (float) $w->held) > 0.004) {
                        $flag($w->passenger_id, 'books', ['issue' => 'BOOKS_DIFFER', 'balance' => (float) $w->balance, 'entries' => $entries, 'held' => (float) $w->held, 'holds' => $holds]);
                    }
                });
            }
        });

        foreach (GatewayPayment::with('payable')->where('purpose', GatewayPayment::PITAKA_TOPUP)->where('status', 'PAID')->whereBetween('paid_at', [$from, $to])->get() as $g) {
            if ($g->payable instanceof PitakaTopup && ! PassengerWalletEntry::where('external_reference', 'PITAKA_TOPUP:'.$g->payable->id)->exists()) {
                $flag($g->payable->passenger_id, 'not-credited:'.$g->payable->id, ['issue' => 'TOPUP_NOT_CREDITED', 'amount' => (float) $g->amount, 'topup_id' => $g->payable->id]);
            }
        }

        $busy = fn (string $type, CarbonInterface $since, int $min) => PassengerWalletEntry::join('passenger_wallets', 'passenger_wallets.id', '=', 'passenger_wallet_entries.wallet_id')
            ->where('type', $type)->whereBetween('passenger_wallet_entries.created_at', [$since, $to])
            ->groupBy('passenger_id')->havingRaw('COUNT(*) >= ?', [$min])
            ->selectRaw('passenger_id, COUNT(*) as times, SUM(amount) as total')->toBase()->get();
        foreach ($busy('TOP_UP', $from, self::MANY_TOPUPS) as $r) {
            $flag($r->passenger_id, 'topups:'.$day->toDateString(), ['issue' => 'MANY_TOPUPS', 'times' => (int) $r->times, 'amount' => (float) $r->total]);
        }
        foreach ($busy('REFUND', $from->copy()->subDays(6), self::MANY_REFUNDS) as $r) {
            $flag($r->passenger_id, 'refunds:'.$day->isoFormat('GGGG-[W]WW'), ['issue' => 'MANY_REFUNDS', 'times' => (int) $r->times, 'amount' => (float) $r->total]);
        }

        return ['wallets' => PassengerWallet::count(), 'issues' => $issues];
    }

    /** Raises (or adds to) a Pitaka fraud flag for an admin to review. */
    public function flag(string $passengerId, string $key, array $evidence): void
    {
        $flag = FraudFlag::firstOrNew(['signal_key' => 'pitaka:'.$passengerId.':'.$key]);
        $flag->fill(['type' => 'PITAKA', 'user_id' => $passengerId, 'count' => ($flag->count ?? 0) + 1, 'evidence' => $evidence, 'last_seen_at' => now()]);
        if (! $flag->exists) {
            $flag->status = 'OPEN';
        }
        $flag->save();
    }

    /**
     * Phase 45.5, at drop-off: takes a Pitaka fare and marks the ride's payment paid. When the
     * fare went up past what was held, the rest is a cash payment the driver collects. Returns the
     * pesos paid by Pitaka (0 when the ride was not paid with it). Safe to call twice.
     */
    public function payAtDropOff(Booking $booking): float
    {
        return DB::transaction(function () use ($booking) {
            $payment = Payment::where('booking_id', $booking->id)->where('payment_method', 'PITAKA')->lockForUpdate()->latest()->first();
            if (! $payment) {
                return 0.0;
            }
            if ($payment->status !== 'PENDING') {
                return $payment->status === 'PAID' ? (float) $payment->amount : 0.0;
            }
            $fare = (float) $booking->fresh()->calculated_fare;
            $taken = $this->capture($booking, $fare);
            $rest = round($fare - $taken, 2);

            if ($taken > 0) {
                $payment->update(['amount' => $taken, 'status' => 'PAID', 'paid_at' => now()]);
            } else {
                $payment->update(['payment_method' => 'CASH']);   // nothing was held: the driver collects it all
                $rest = 0.0;
            }
            if ($rest > 0.004) {
                Payment::create(['booking_id' => $booking->id, 'passenger_id' => $booking->passenger_id, 'amount' => $rest, 'payment_method' => 'CASH', 'status' => 'PENDING']);
            }

            return $taken;
        });
    }

    /** The Pitaka screen: balance, what is held, and the latest entries. */
    public function summary(User $passenger, int $limit = 30): array
    {
        $wallet = $this->wallet($passenger);

        return [
            'enabled' => self::enabled(),
            'balance' => (float) $wallet->balance,
            'held' => (float) $wallet->held,
            'available' => $wallet->available(),
            'is_frozen' => $wallet->is_frozen,
            'topup' => [
                'enabled' => self::topupEnabled() && app(GatewayPaymentService::class)->enabled(),
                'amounts' => self::topupAmounts(),
                'methods' => GatewayPaymentService::METHODS,
                'max_balance' => self::maxBalance(),
                'daily_limit' => self::dailyTopupLimit(),
            ],
            'entries' => $wallet->entries()->latest('created_at')->limit($limit)->get()
                ->map(fn (PassengerWalletEntry $e) => [
                    'id' => $e->id, 'type' => $e->type, 'amount' => (float) $e->amount,
                    'balance_after' => (float) $e->balance_after, 'description' => $e->description,
                    'booking_id' => $e->reference_type === (new Booking)->getMorphClass() ? $e->reference_id : null,
                    'created_at' => $e->created_at?->toIso8601String(),
                ])->all(),
        ];
    }

    /** Writes one entry on a wallet already locked by the caller. */
    private function write(PassengerWallet $wallet, float $signed, string $type, string $description, ?Model $reference, ?string $externalRef = null, ?string $byUserId = null): PassengerWalletEntry
    {
        $wallet->balance = round((float) $wallet->balance + $signed, 2);
        if ($wallet->balance < 0 || (float) $wallet->held > (float) $wallet->balance + 0.001) {
            throw new PitakaException(PitakaException::SHORT, 'Not enough in Pitaka.');
        }
        $wallet->save();

        return PassengerWalletEntry::create([
            'wallet_id' => $wallet->id, 'amount' => $signed, 'balance_after' => $wallet->balance, 'type' => $type,
            'reference_type' => $reference?->getMorphClass(), 'reference_id' => $reference?->getKey(),
            'external_reference' => $externalRef, 'description' => mb_substr($description, 0, 255), 'created_by' => $byUserId,
        ]);
    }
}
