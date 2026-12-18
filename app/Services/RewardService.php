<?php

namespace App\Services;

use App\Exceptions\DispatchException;
use App\Models\Booking;
use App\Models\DriverWallet;
use App\Models\PassengerVoucher;
use App\Models\PromoCode;
use App\Models\Referral;
use App\Models\RewardPointEntry;
use App\Models\SystemConfiguration;
use App\Models\Town;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Support\Text;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 23, passenger rewards.
 *  - Points: each completed ride booked in the app earns points; every block of points (100 by
 *    default) is worth a set amount off a fare (₱10).
 *  - Vouchers: ₱ or % off one ride, claimed with a promo code or earned by a referral.
 *  - Referrals: a new passenger enters a friend's code before their first ride; after that
 *    first completed ride both get a voucher.
 *
 * One reward per ride, chosen when booking. The fare the passenger pays (calculated_fare) is
 * after the reward; iPasada pays the reward into the driver's wallet when the ride is completed,
 * and commission is on the full fare. A cancelled or missed ride gives the points or voucher back.
 */
class RewardService
{
    public const SETTINGS = [
        'REWARD_POINTS_PER_RIDE' => 10,
        'REWARD_POINTS_PER_BLOCK' => 100,
        'REWARD_BLOCK_PESOS' => 10,
        'REFERRAL_REWARD_PESOS' => 10,
        'REFERRAL_MONTHLY_CAP' => 10,
        'REWARD_POINTS_EXPIRY_MONTHS' => 12,   // Phase 38.5; 0: points never expire
    ];

    /** Passengers are reminded this many days before points expire. */
    public const EXPIRY_REMINDER_DAYS = 30;

    /** How long a referral voucher can be used. */
    public const REFERRAL_VOUCHER_DAYS = 60;

    /** A friend's code can be entered this many days after signing up, before the first ride. */
    public const REFERRAL_ENTRY_DAYS = 14;

    public function __construct(private readonly PushNotificationService $push, private readonly ActivityLoggerService $logger, private readonly RewardBudgetService $budget) {}

    /** Phase 35.5: a town's own value (points per ride) wins over the system setting. */
    public static function setting(string $key, ?string $town = null): int
    {
        $v = Town::setting($town, $key) ?? SystemConfiguration::where('key', $key)->value('value');

        return is_numeric($v) ? max(0, (int) $v) : self::SETTINGS[$key];
    }

    public function pointsBalance(string $passengerId): int
    {
        return (int) RewardPointEntry::where('passenger_id', $passengerId)->sum('points');
    }

    /**
     * Phase 38.5: points that have expired (or will by $at) and are not yet taken off. Points are
     * used oldest first, so what is left of the points earned before the cutoff is everything
     * earned then less everything taken off since (rides, expiries, corrections). A REFUND (a
     * cancelled ride giving points back) undoes a use rather than earning new points, so
     * cancelling a ride does not make old points young again.
     */
    public function pointsExpiring(string $passengerId, ?Carbon $at = null): int
    {
        $months = self::setting('REWARD_POINTS_EXPIRY_MONTHS');
        if ($months <= 0) {
            return 0;
        }
        $cutoff = ($at ?? now())->copy()->subMonthsNoOverflow($months);
        $row = RewardPointEntry::where('passenger_id', $passengerId)
            ->selectRaw("COALESCE(SUM(CASE WHEN points > 0 AND reason <> 'REFUND' AND created_at <= ? THEN points ELSE 0 END), 0) AS old_points", [$cutoff])
            ->selectRaw("COALESCE(SUM(CASE WHEN points < 0 THEN -points WHEN reason = 'REFUND' THEN -points ELSE 0 END), 0) AS used")
            ->toBase()->first();

        return max(0, (int) $row->old_points - (int) $row->used);
    }

    /** Takes expired points off. Safe to run again: what is taken off counts as used. */
    public function expirePoints(string $passengerId): int
    {
        return (int) DB::transaction(function () use ($passengerId) {
            User::whereKey($passengerId)->lockForUpdate()->value('id');   // one run at a time per passenger
            $points = $this->pointsExpiring($passengerId);
            if ($points > 0) {
                RewardPointEntry::create(['passenger_id' => $passengerId, 'points' => -$points, 'reason' => 'EXPIRE',
                    'note' => 'Points older than '.self::setting('REWARD_POINTS_EXPIRY_MONTHS').' months']);
            }

            return $points;
        });
    }

    /** The next points to expire within the reminder window: [points, date] or null. */
    public function nextExpiry(string $passengerId): ?array
    {
        $months = self::setting('REWARD_POINTS_EXPIRY_MONTHS');
        $soon = $this->pointsExpiring($passengerId, now()->addDays(self::EXPIRY_REMINDER_DAYS)) - $this->pointsExpiring($passengerId);
        if ($months <= 0 || $soon <= 0) {
            return null;
        }
        // The oldest points still held decide the date.
        $used = (int) -RewardPointEntry::where('passenger_id', $passengerId)->where(fn ($q) => $q->where('points', '<', 0)->orWhere('reason', 'REFUND'))->sum('points');
        $date = null;
        foreach (RewardPointEntry::where('passenger_id', $passengerId)->where('points', '>', 0)->where('reason', '<>', 'REFUND')->orderBy('created_at')->cursor() as $e) {
            $used -= $e->points;
            if ($used < 0) {
                $date = $e->created_at->copy()->addMonthsNoOverflow($months);
                break;
            }
        }

        return $date ? ['points' => $soon, 'on' => $date] : null;
    }

    /** Daily: takes expired points off and reminds passengers whose points expire soon. */
    public function runPointsExpiry(): array
    {
        $months = self::setting('REWARD_POINTS_EXPIRY_MONTHS');
        if ($months <= 0) {
            return ['expired' => 0, 'reminded' => 0];
        }
        $expired = $reminded = 0;
        $passengers = RewardPointEntry::where('points', '>', 0)->where('created_at', '<=', now()->addDays(self::EXPIRY_REMINDER_DAYS)->subMonthsNoOverflow($months))
            ->distinct()->pluck('passenger_id');
        foreach ($passengers as $id) {
            $expired += $this->expirePoints($id);
            $next = $this->nextExpiry($id);
            // Once per batch of points: the date names the batch.
            if ($next && Cache::add("points-expiry-reminder:{$id}:".$next['on']->toDateString(), true, now()->addDays(self::EXPIRY_REMINDER_DAYS + 5))) {
                $user = User::find($id);
                if ($user) {
                    rescue(fn () => $this->push->send($user, Text::for($user, 'Points expiring soon'),
                        Text::for($user, '{points} of your reward points expire on {date}. Use them on your next ride.', [
                            'points' => number_format($next['points']), 'date' => $next['on']->timezone('Asia/Manila')->format('M j'),
                        ]), ['type' => 'REWARD_POINTS_EXPIRING']), report: false);
                    $reminded++;
                }
            }
        }

        return ['expired' => $expired, 'reminded' => $reminded];
    }

    public function referralCode(User $passenger): string
    {
        if ($passenger->referral_code) {
            return $passenger->referral_code;
        }
        $first = Str::upper(Str::limit(preg_replace('/[^A-Za-z]/', '', (string) $passenger->full_name), 4, ''));
        for ($i = 0; $i < 10; $i++) {
            $code = str_pad($first ?: 'RIDE', 4, 'X').Str::upper(Str::random(4));
            $code = strtr($code, ['0' => '8', 'O' => 'Q', '1' => '7', 'I' => 'J', 'L' => 'K']);
            try {
                $passenger->forceFill(['referral_code' => $code])->save();

                return $code;
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }
        throw new \RuntimeException('Could not make a referral code.');
    }

    public function hasCompletedRide(string $passengerId): bool
    {
        return Booking::where('passenger_id', $passengerId)->where('status', 'COMPLETED')->exists();
    }

    public function canEnterReferral(User $passenger): bool
    {
        return $passenger->created_at->gt(now()->subDays(self::REFERRAL_ENTRY_DAYS))
            && ! Referral::where('referred_id', $passenger->id)->exists()
            && ! $this->hasCompletedRide($passenger->id);
    }

    /** @throws \DomainException with a message for the passenger */
    public function enterReferral(User $passenger, string $code): Referral
    {
        if (! $this->canEnterReferral($passenger)) {
            throw new \DomainException('A friend’s code can only be added in your first '.self::REFERRAL_ENTRY_DAYS.' days, before your first ride.');
        }
        $referrer = User::where('referral_code', Str::upper(trim($code)))->where('role', 'PASSENGER')->where('is_active', true)->first();
        if (! $referrer || $referrer->id === $passenger->id) {
            throw new \DomainException('That code is not right. Check it with your friend.');
        }
        if (Referral::where('referrer_id', $passenger->id)->where('referred_id', $referrer->id)->exists()) {
            throw new \DomainException('You invited this friend, so you cannot use their code.');
        }
        $referral = Referral::create(['referrer_id' => $referrer->id, 'referred_id' => $passenger->id, 'status' => 'PENDING']);
        $this->logger->log('referral_entered', $referral, null, ['referrer_id' => $referrer->id]);

        return $referral;
    }

    /** @throws \DomainException with a message for the passenger */
    public function claimPromo(User $passenger, string $code): PassengerVoucher
    {
        return DB::transaction(function () use ($passenger, $code) {
            $promo = PromoCode::where('code', Str::upper(trim($code)))->lockForUpdate()->first();
            if ($promo && PassengerVoucher::where('passenger_id', $passenger->id)->where('promo_code_id', $promo->id)->exists()) {
                throw new \DomainException('You already added this promo code.');
            }
            if (! $promo || ! $promo->isClaimable()) {
                throw new \DomainException($promo && $promo->max_uses !== null && $promo->uses_count >= $promo->max_uses
                    ? 'This promo code has been used up.' : 'That promo code is not valid or has ended.');
            }
            if ($promo->new_riders_only && $this->hasCompletedRide($passenger->id)) {
                throw new \DomainException('This promo is for first rides only.');
            }
            // Phase 38.4: the month's discount budget is used up.
            if ($this->budget->reached('DISCOUNTS', Town::ofUser($passenger))) {
                throw new \DomainException('Promos are paused for the rest of the month. Try again on the 1st.');
            }
            $promo->increment('uses_count');
            $expires = now()->addDays($promo->valid_days);
            if ($promo->ends_at && $promo->ends_at->lt($expires)) {
                $expires = $promo->ends_at->copy();
            }
            $voucher = PassengerVoucher::create([
                'passenger_id' => $passenger->id, 'source' => 'PROMO', 'promo_code_id' => $promo->id, 'label' => $promo->description,
                'amount_off' => $promo->amount_off, 'percent_off' => $promo->percent_off, 'max_off' => $promo->max_off,
                'min_fare' => $promo->min_fare, 'toda_id' => $promo->toda_id, 'expires_at' => $expires,
            ]);
            $this->logger->log('promo_claimed', $voucher, null, ['code' => $promo->code]);

            return $voucher;
        });
    }

    /**
     * Checks the reward chosen at booking before anything is dispatched.
     *
     * @param  array{points?: bool, voucher_id?: ?string}  $reward
     *
     * @throws DispatchException REWARD_UNAVAILABLE
     */
    public function assertUsable(User $passenger, array $reward): void
    {
        if (! empty($reward['points']) && $this->pointsBalance($passenger->id) < self::setting('REWARD_POINTS_PER_BLOCK')) {
            throw $this->unavailable('You do not have enough points yet.');
        }
        if (! empty($reward['voucher_id'])) {
            $this->usableVoucher($passenger, $reward['voucher_id']);
        }
    }

    /**
     * The discount for this fare, and what it uses.
     *
     * @return array{0: float, 1: int, 2: ?PassengerVoucher} discount, points, voucher
     *
     * @throws DispatchException REWARD_UNAVAILABLE
     */
    public function price(User $passenger, array $reward, float $total, string $todaId): array
    {
        if (! empty($reward['voucher_id'])) {
            $voucher = $this->usableVoucher($passenger, $reward['voucher_id']);
            if ($voucher->toda_id && $voucher->toda_id !== $todaId) {
                throw $this->unavailable('This voucher is for rides with another TODA.');
            }
            $off = $voucher->discountOn($total);
            if ($off === null) {
                throw $this->unavailable('This voucher needs a fare of ₱'.number_format((float) $voucher->min_fare, 2).' or more.');
            }

            return [$off, 0, $voucher];
        }
        if (! empty($reward['points'])) {
            $perBlock = max(1, self::setting('REWARD_POINTS_PER_BLOCK'));
            $value = self::setting('REWARD_BLOCK_PESOS');
            $blocks = $value > 0 ? min(intdiv($this->pointsBalance($passenger->id), $perBlock), (int) floor($total / $value)) : 0;
            if ($blocks < 1) {
                throw $this->unavailable($value > 0 && $total < $value ? 'This fare is too small to use points.' : 'You do not have enough points yet.');
            }

            return [(float) ($blocks * $value), $blocks * $perBlock, null];
        }

        return [0.0, 0, null];
    }

    /** Holds the points or voucher for the booking just made (inside the booking's transaction). */
    public function hold(Booking $booking, int $points, ?PassengerVoucher $voucher): void
    {
        if ($voucher) {
            $held = PassengerVoucher::whereKey($voucher->id)->where('status', 'AVAILABLE')->update(['status' => 'RESERVED', 'booking_id' => $booking->id]);
            if (! $held) {
                throw $this->unavailable('This voucher was just used on another ride.');
            }
        }
        if ($points > 0) {
            RewardPointEntry::create(['passenger_id' => $booking->passenger_id, 'points' => -$points, 'reason' => 'REDEEM', 'booking_id' => $booking->id, 'note' => 'Used on a ride']);
        }
    }

    /** Called when a booking's status changes. */
    public function onStatusChanged(Booking $booking): void
    {
        if ($booking->status === 'COMPLETED') {
            $this->completed($booking);
        } elseif (in_array($booking->status, ['CANCELLED', 'NO_SHOW'], true)) {
            $this->giveBack($booking);
        }
    }

    private function completed(Booking $booking): void
    {
        if ($booking->voucher_id) {
            PassengerVoucher::whereKey($booking->voucher_id)->update(['status' => 'USED', 'used_at' => now()]);
        }
        $discount = (float) $booking->reward_discount;
        $driverId = $booking->trip?->driver_id;
        $town = Town::ofToda($booking->toda_id);
        if ($discount > 0 && $driverId) {
            $this->creditDriver($booking, $driverId, $discount);
            $this->budget->afterSpend('DISCOUNTS', $town);   // Phase 38.4
        }
        if (($booking->booking_channel ?? 'APP') !== 'APP') {
            return;   // walk-ins and texts share one account, so they earn nothing
        }
        // Phase 38.4: with the month's discount budget used up, no new points or referral gifts.
        $stopped = $this->budget->reached('DISCOUNTS', $town);

        $points = $stopped ? 0 : self::setting('REWARD_POINTS_PER_RIDE', $town);
        if ($points > 0 && ! RewardPointEntry::where('booking_id', $booking->id)->where('reason', 'EARN')->exists()) {
            RewardPointEntry::create(['passenger_id' => $booking->passenger_id, 'points' => $points, 'reason' => 'EARN', 'booking_id' => $booking->id, 'note' => 'Completed ride']);
        }
        $this->rewardReferral($booking, $stopped);
    }

    private function creditDriver(Booking $booking, string $driverId, float $amount): void
    {
        if (WalletTransaction::where('type', 'REWARD_CREDIT')->where('reference_id', $booking->id)->exists()) {
            return;
        }
        $wallet = DriverWallet::firstOrCreate(['driver_id' => $driverId], ['balance' => 0, 'is_locked' => false]);
        $wallet = DriverWallet::whereKey($wallet->id)->lockForUpdate()->first();
        $wallet->balance = round((float) $wallet->balance + $amount, 2);
        if ($wallet->balance >= 0) {
            $wallet->is_locked = false;
        }
        $wallet->save();
        WalletTransaction::create([
            'wallet_id' => $wallet->id, 'amount' => $amount, 'type' => 'REWARD_CREDIT', 'source' => 'SYSTEM', 'reference_id' => $booking->id,
            'description' => 'Passenger discount paid by iPasada (₱'.number_format($amount, 2).')',
        ]);
    }

    /** The friend's first completed ride: a voucher each, up to the referrer's monthly cap. */
    private function rewardReferral(Booking $booking, bool $budgetReached = false): void
    {
        $referral = Referral::where('referred_id', $booking->passenger_id)->where('status', 'PENDING')->first();
        if (! $referral || Booking::where('passenger_id', $booking->passenger_id)->where('status', 'COMPLETED')->count() !== 1) {
            return;
        }
        $amount = $budgetReached ? 0 : self::setting('REFERRAL_REWARD_PESOS');
        $capped = $budgetReached || Referral::where('referrer_id', $referral->referrer_id)->where('status', 'REWARDED')
            ->where('rewarded_at', '>=', now()->startOfMonth())->count() >= self::setting('REFERRAL_MONTHLY_CAP');
        $referral->update(['status' => $capped ? 'CAPPED' : 'REWARDED', 'booking_id' => $booking->id, 'rewarded_at' => now()]);
        if ($amount <= 0) {
            return;
        }

        $referred = User::find($referral->referred_id);
        $give = fn (User $to, string $label) => PassengerVoucher::create([
            'passenger_id' => $to->id, 'source' => 'REFERRAL', 'label' => $label, 'amount_off' => $amount, 'expires_at' => now()->addDays(self::REFERRAL_VOUCHER_DAYS),
        ]);
        $peso = '₱'.$amount;
        $give($referred, 'Welcome gift from '.strtok((string) $referral->referrer->full_name, ' '));
        rescue(fn () => $this->push->send($referred, Text::for($referred, 'You got {amount} off', ['amount' => $peso]), Text::for($referred, 'Thanks for riding! {amount} off your next ride is in Rewards.', ['amount' => $peso]), ['type' => 'REWARD']), report: false);
        if (! $capped) {
            $give($referral->referrer, 'For inviting '.strtok((string) $referred->full_name, ' '));
            rescue(fn () => $this->push->send($referral->referrer, Text::for($referral->referrer, 'Your friend took a ride'), Text::for($referral->referrer, '{name} finished their first ride. {amount} off your next ride is in Rewards.', ['name' => strtok((string) $referred->full_name, ' '), 'amount' => $peso]), ['type' => 'REWARD']), report: false);
        }
        $this->logger->log('referral_rewarded', $referral, null, ['amount' => $amount, 'capped' => $capped]);
    }

    private function giveBack(Booking $booking): void
    {
        if ($booking->voucher_id) {
            PassengerVoucher::whereKey($booking->voucher_id)->where('status', 'RESERVED')->where('booking_id', $booking->id)
                ->update(['status' => 'AVAILABLE', 'booking_id' => null]);
        }
        if ($booking->reward_points > 0 && ! RewardPointEntry::where('booking_id', $booking->id)->where('reason', 'REFUND')->exists()) {
            RewardPointEntry::create(['passenger_id' => $booking->passenger_id, 'points' => $booking->reward_points, 'reason' => 'REFUND', 'booking_id' => $booking->id, 'note' => 'Ride did not happen']);
        }
    }

    private function usableVoucher(User $passenger, string $id): PassengerVoucher
    {
        $voucher = PassengerVoucher::where('passenger_id', $passenger->id)->find($id);
        if (! $voucher || $voucher->status !== 'AVAILABLE' || $voucher->expires_at->isPast()) {
            throw $this->unavailable('This voucher can no longer be used.');
        }

        return $voucher;
    }

    private function unavailable(string $message): DispatchException
    {
        return new DispatchException(DispatchException::REWARD_UNAVAILABLE, $message, 422);
    }

    /** GET /passenger/rewards */
    public function summary(User $passenger): array
    {
        $perBlock = self::setting('REWARD_POINTS_PER_BLOCK');
        $balance = $this->pointsBalance($passenger->id);
        $code = $this->referralCode($passenger);
        $amount = self::setting('REFERRAL_REWARD_PESOS');

        return [
            'points' => [
                'balance' => $balance,
                'per_ride' => self::setting('REWARD_POINTS_PER_RIDE', Town::ofUser($passenger)),
                'per_block' => $perBlock,
                'block_pesos' => self::setting('REWARD_BLOCK_PESOS'),
                'worth' => $perBlock > 0 ? intdiv($balance, $perBlock) * self::setting('REWARD_BLOCK_PESOS') : 0,
                'expiry_months' => self::setting('REWARD_POINTS_EXPIRY_MONTHS'),
                'expiring' => ($next = $this->nextExpiry($passenger->id)) ? ['points' => $next['points'], 'on' => $next['on']->toIso8601String()] : null,
                'history' => RewardPointEntry::where('passenger_id', $passenger->id)->latest()->limit(20)->get()
                    ->map(fn ($e) => ['points' => $e->points, 'reason' => $e->reason, 'note' => $e->note, 'created_at' => $e->created_at->toIso8601String()])->values(),
            ],
            'vouchers' => PassengerVoucher::where('passenger_id', $passenger->id)->where('status', 'AVAILABLE')->where('expires_at', '>', now())
                ->orderBy('expires_at')->get()->map->toApi()->values(),
            'referral' => [
                'code' => $code,
                'reward_pesos' => $amount,
                'share_message' => "Ride a tricycle with iPasada! Use my code {$code} when you sign up and we both get ₱{$amount} off after your first ride.",
                'can_enter_code' => $this->canEnterReferral($passenger),
                'entered' => Referral::where('referred_id', $passenger->id)->exists(),
                'invited' => Referral::where('referrer_id', $passenger->id)->count(),
                'rewarded' => Referral::where('referrer_id', $passenger->id)->where('status', 'REWARDED')->count(),
            ],
        ];
    }
}
