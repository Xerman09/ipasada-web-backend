<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Achievement;
use App\Models\Booking;
use App\Models\DriverConductAction;
use App\Models\DriverWallet;
use App\Models\PassengerVoucher;
use App\Models\RatingFeedback;
use App\Models\Referral;
use App\Models\RewardPointEntry;
use App\Models\SystemConfiguration;
use App\Models\Town;
use App\Models\Trip;
use App\Models\User;
use App\Models\UserAchievement;
use App\Models\WalletTransaction;
use App\Support\Text;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 42, achievements. A person's badges are checked:
 *  - a passenger's (and the friend's who invited them) at drop-off;
 *  - a driver's when the trip is completed and after a rating, never during a trip;
 *  - everyone's who may have something new once a day, which also covers the badges about time.
 *
 * Each badge is given once and its reward paid once (one locked row per person and badge). A
 * badge already reached by launch day, or before an admin added or changed it, is given without
 * the reward. With the month's budget used up the badge is given and the reward waits.
 */
class AchievementService
{
    /** Days a badge voucher can be used. */
    public const VOUCHER_DAYS = 60;

    /** Turned on in Configuration; off by default. */
    public const SWITCH = 'ACHIEVEMENTS_ENABLED';

    /** When it was first turned on: rewards are paid for badges reached after this. */
    public const LAUNCHED = 'ACHIEVEMENTS_LAUNCHED_ON';

    private const ON_TRIP = ['ASSIGNED', 'DRIVER_ARRIVED', 'IN_PROGRESS'];

    public function __construct(
        private readonly PushNotificationService $push,
        private readonly ActivityLoggerService $logger,
        private readonly RewardBudgetService $budget,
        private readonly IncentiveService $incentives,
    ) {}

    public static function enabled(): bool
    {
        return SystemConfiguration::where('key', self::SWITCH)->value('value') === '1';
    }

    public static function launchedAt(): ?CarbonImmutable
    {
        $value = SystemConfiguration::where('key', self::LAUNCHED)->value('value');

        return filled($value) ? CarbonImmutable::parse($value, 'Asia/Manila')->setTimezone(config('app.timezone')) : null;
    }

    /** The passenger's drop-off: their badges, and Friend Bringer for whoever invited them. */
    public function onDropOff(Booking $booking): void
    {
        if (($booking->booking_channel ?? 'APP') !== 'APP' || ! self::enabled()) {
            return;   // walk-ins and texts share one account
        }
        if ($booking->passenger) {
            $this->check($booking->passenger);
        }
        $friend = Referral::with('referrer')->where('booking_id', $booking->id)->first()?->referrer;
        if ($friend) {
            $this->check($friend);
        }
    }

    /**
     * Updates the person's progress and gives the badges they reached.
     *
     * @return Collection<int, UserAchievement> badges earned now
     */
    public function check(User $user): Collection
    {
        $earned = collect();
        if (! $user->is_active || ! self::enabled() || $this->isOnTrip($user)) {
            return $earned;
        }
        $rows = UserAchievement::where('user_id', $user->id)->get()->keyBy('achievement_id');
        foreach ($this->badgesFor($user) as $badge) {
            $row = $rows->get($badge->id);
            if ($row?->earned_at) {
                continue;
            }
            [$progress, $met] = $this->measure($user, $badge, CarbonImmutable::now());
            $row ??= UserAchievement::firstOrCreate(['user_id' => $user->id, 'achievement_id' => $badge->id]);
            if ($row->progress !== $progress) {
                $row->update(['progress' => $progress]);
            }
            if ($met && ($given = $this->give($user, $badge, $row))) {
                $earned->push($given);
            }
        }

        return $earned;
    }

    /** @return Collection<int, Achievement> badges that are on, for this person's role and town */
    private function badgesFor(User $user): Collection
    {
        $town = Town::ofUser($user);

        return Achievement::where('audience', $user->hasRole(UserRole::DRIVER) ? 'DRIVER' : 'PASSENGER')->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('town')->when($town, fn ($q) => $q->orWhere('town', $town)))
            ->orderBy('sort_order')->orderBy('created_at')->get();
    }

    private function isOnTrip(User $user): bool
    {
        return $user->hasRole(UserRole::DRIVER) && Trip::where('driver_id', $user->id)->whereIn('status', self::ON_TRIP)->exists();
    }

    /**
     * How far the person was at $at, and whether they had reached the badge by then.
     *
     * @return array{0: int, 1: bool}
     */
    public function measure(User $user, Achievement $badge, CarbonImmutable $at): array
    {
        if ($badge->criterion === 'WEEKS_IN_A_ROW') {
            [$now, $best] = $this->weeksInARow($user, $at);

            return [$best >= $badge->target ? $badge->target : $now, $best >= $badge->target];
        }
        if ($badge->criterion === 'RATING') {
            $last = RatingFeedback::where('driver_id', $user->id)->where('created_at', '<=', $at)->latest()->limit($badge->target)->pluck('rating');

            return [$last->count(), $last->count() >= $badge->target && round((float) $last->avg(), 2) >= (float) $badge->min_rating];
        }
        $driver = $badge->audience === 'DRIVER';
        $ever = CarbonImmutable::create(2000);
        $done = match ($badge->criterion) {
            // At most 2 rides a day with the same passenger, like the driver goals.
            'RIDES' => $driver ? array_sum($this->incentives->passengersByDay($user->id, $ever, $at)) : $this->rides($user, $at)->count(),
            'ERRANDS' => $driver ? array_sum($this->incentives->passengersByDay($user->id, $ever, $at, errandsOnly: true)) : $this->rides($user, $at)->whereHas('errand')->count(),
            'FRIENDS' => Referral::where('referrer_id', $user->id)->whereIn('status', ['REWARDED', 'CAPPED'])->where('rewarded_at', '<=', $at)->count(),
            'CLEAN_MONTHS' => $this->cleanMonths($user, $at, $badge->target),
            default => 0,
        };

        return [min($done, $badge->target), $done >= $badge->target];
    }

    /** @return Builder<Booking> the passenger's completed rides booked in the app */
    private function rides(User $user, CarbonImmutable $at): Builder
    {
        return Booking::where('passenger_id', $user->id)->where('status', 'COMPLETED')->where('dropped_off_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('booking_channel')->orWhere('booking_channel', 'APP'));
    }

    /** @return array{0: int, 1: int} the run of weeks (Monday to Sunday) still going, and the longest one */
    private function weeksInARow(User $user, CarbonImmutable $at): array
    {
        $weeks = $this->rides($user, $at)->toBase()->distinct()
            ->selectRaw('DATE_SUB(DATE(dropped_off_at), INTERVAL WEEKDAY(dropped_off_at) DAY) AS w')->orderBy('w')->pluck('w');
        $run = $best = 0;
        $last = null;
        foreach ($weeks as $week) {
            $week = CarbonImmutable::parse($week);
            $run = $last && $last->addWeek()->isSameDay($week) ? $run + 1 : 1;
            $best = max($best, $run);
            $last = $week;
        }
        // This week is still open, so a run that reached last week is still going.
        $going = $last && $last->gte($at->startOfWeek()->subWeek());

        return [$going ? $run : 0, $best];
    }

    /**
     * Full months back from $at, each with a passenger dropped off and no warning or suspension.
     * A withdrawn warning does not count; a suspension does, whether served or ended early.
     */
    private function cleanMonths(User $driver, CarbonImmutable $at, int $most): int
    {
        $rides = DB::table('bookings')->join('trips', 'trips.id', '=', 'bookings.trip_id')->where('trips.driver_id', $driver->id)
            ->where('bookings.status', 'COMPLETED')->where('bookings.is_delete', false);
        $first = (clone $rides)->min('bookings.dropped_off_at');
        $months = 0;
        while ($first && $months < $most) {
            $from = $at->subMonthsNoOverflow($months + 1);
            $to = $at->subMonthsNoOverflow($months);
            $drove = CarbonImmutable::parse($first)->lte($from)
                && (clone $rides)->where('bookings.dropped_off_at', '>', $from)->where('bookings.dropped_off_at', '<=', $to)->exists();
            if (! $drove || DriverConductAction::where('driver_id', $driver->id)->where('created_at', '>', $from)->where('created_at', '<=', $to)
                ->where(fn ($q) => $q->where('action', 'SUSPENSION')->orWhereNull('lifted_at'))->exists()) {
                break;
            }
            $months++;
        }

        return $months;
    }

    /** Whether the badge was already reached before rewards started for it. */
    private function reachedBefore(User $user, Achievement $badge): bool
    {
        $starts = array_filter([self::launchedAt(), $badge->rewards_from ? CarbonImmutable::instance($badge->rewards_from) : null]);

        return $starts !== [] && $this->measure($user, $badge, max($starts))[1];
    }

    /** Gives the badge once, with its reward. Null when another request gave it a moment ago. */
    private function give(User $user, Achievement $badge, UserAchievement $row): ?UserAchievement
    {
        $past = $this->reachedBefore($user, $badge);
        $hasReward = ! $past && $badge->reward_type !== 'NONE' && $badge->reward_amount > 0;
        $town = Town::ofUser($user);
        $waits = $hasReward && $this->budget->reached($this->budgetKind($badge->reward_type), $town);
        $todaId = $badge->audience === 'DRIVER' ? ($this->incentives->todaIdsOf($user->id)[0] ?? null) : null;

        $given = DB::transaction(function () use ($badge, $row, $past, $hasReward, $waits, $todaId) {
            $row = UserAchievement::whereKey($row->id)->lockForUpdate()->firstOrFail();
            if ($row->earned_at) {
                return null;
            }
            $row->update([
                'progress' => $badge->target, 'earned_at' => now(), 'from_past_rides' => $past, 'seen_at' => $past ? now() : null,
                'reward_type' => $hasReward ? $badge->reward_type : 'NONE', 'reward_amount' => $hasReward ? $badge->reward_amount : 0,
                'reward_status' => $hasReward ? 'PENDING' : 'NONE', 'toda_id' => $todaId,
            ]);
            if ($hasReward && ! $waits) {
                $this->pay($row, $badge->name);
            }

            return $row;
        });
        if (! $given) {
            return null;
        }

        $this->logger->log('achievement_earned', $given, null, ['achievement' => $badge->name, 'reward' => $given->reward_type, 'amount' => $given->reward_amount, 'reward_status' => $given->reward_status, 'past' => $past]);
        $this->afterPaid($given, $town);
        if (! $past) {
            $this->announce($user, $given, $badge->name);
        }

        return $given;
    }

    /** Pays the reward of an earned badge. Called inside a transaction with its row locked. */
    private function pay(UserAchievement $row, string $name): void
    {
        $label = 'Badge: '.$name;
        if ($row->reward_type === 'POINTS') {
            RewardPointEntry::create(['passenger_id' => $row->user_id, 'points' => $row->reward_amount, 'reason' => 'ACHIEVEMENT', 'note' => $label]);
        } elseif ($row->reward_type === 'VOUCHER') {
            PassengerVoucher::create(['passenger_id' => $row->user_id, 'source' => 'ACHIEVEMENT', 'label' => $label, 'amount_off' => $row->reward_amount, 'expires_at' => now()->addDays(self::VOUCHER_DAYS)]);
        } else {
            $wallet = DriverWallet::firstOrCreate(['driver_id' => $row->user_id], ['balance' => 0, 'is_locked' => false]);
            $wallet = DriverWallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
            $wallet->balance = round((float) $wallet->balance + $row->reward_amount, 2);
            if ($wallet->balance >= 0) {
                $wallet->is_locked = false;
            }
            $wallet->save();
            WalletTransaction::create(['wallet_id' => $wallet->id, 'amount' => $row->reward_amount, 'type' => 'INCENTIVE', 'source' => 'SYSTEM', 'reference_id' => $row->id, 'description' => $label]);
        }
        $row->update(['reward_status' => 'PAID', 'reward_paid_at' => now()]);
    }

    private function budgetKind(string $reward): string
    {
        return $reward === 'WALLET' ? 'BONUSES' : 'DISCOUNTS';
    }

    /** Points and vouchers cost iPasada only when used on a fare; wallet credit costs it now. */
    private function afterPaid(UserAchievement $row, ?string $town): void
    {
        if ($row->reward_status === 'PAID' && $row->reward_type === 'WALLET') {
            $this->budget->afterSpend('BONUSES', $town);
        }
    }

    private function announce(User $user, UserAchievement $row, string $name): void
    {
        rescue(function () use ($user, $row, $name) {
            $vars = ['name' => $name, 'reward' => Achievement::rewardText($row->reward_type, $row->reward_amount, $user)];
            $body = match ($row->reward_status) {
                'PAID' => Text::for($user, 'You earned the “{name}” badge and {reward}.', $vars),
                'PENDING' => Text::for($user, 'You earned the “{name}” badge. Your {reward} comes next month.', $vars),
                default => Text::for($user, 'You earned the “{name}” badge.', $vars),
            };
            $this->push->send($user, Text::for($user, 'New badge'), $body, ['type' => 'ACHIEVEMENT']);
        }, report: false);
    }

    /** Pays rewards that waited for a new month's budget. Returns how many were paid. */
    public function payWaiting(): int
    {
        $paid = 0;
        foreach (UserAchievement::where('reward_status', 'PENDING')->with(['user', 'achievement'])->orderBy('earned_at')->get() as $waiting) {
            $user = $waiting->user;
            if (! $user?->is_active) {
                continue;
            }
            $town = Town::ofUser($user);
            if ($this->budget->reached($this->budgetKind($waiting->reward_type), $town)) {
                continue;
            }
            $name = $waiting->achievement->name;
            $row = DB::transaction(function () use ($waiting, $name) {
                $row = UserAchievement::whereKey($waiting->id)->lockForUpdate()->firstOrFail();
                if ($row->reward_status !== 'PENDING') {
                    return null;
                }
                $this->pay($row, $name);

                return $row;
            });
            if ($row) {
                $paid++;
                $this->afterPaid($row, $town);
                rescue(fn () => $this->push->send($user, Text::for($user, 'Your badge reward is here'), Text::for($user, '{reward} for “{name}” was added.', [
                    'reward' => Achievement::rewardText($row->reward_type, $row->reward_amount, $user), 'name' => $name,
                ]), ['type' => 'ACHIEVEMENT']), report: false);
            }
        }

        return $paid;
    }

    /**
     * Daily: pays waiting rewards, then checks every driver (some badges are about time) and each
     * passenger who rode lately or has a badge not checked yet, such as a new one.
     *
     * @return array{checked: int, earned: int, paid: int}
     */
    public function runDaily(): array
    {
        if (! self::enabled()) {
            return ['checked' => 0, 'earned' => 0, 'paid' => 0];
        }
        $paid = $this->payWaiting();
        $drivers = User::where('role', UserRole::DRIVER)->where('is_active', true)
            ->whereExists(fn ($q) => $q->from('trips')->whereColumn('trips.driver_id', 'users.id')->where('trips.status', 'COMPLETED'));
        $rode = fn ($q) => $q->from('bookings')->whereColumn('bookings.passenger_id', 'users.id')->where('bookings.status', 'COMPLETED');
        $passengers = User::where('role', UserRole::PASSENGER)->where('is_active', true)->whereExists($rode)
            ->where(fn ($q) => $q
                ->whereExists(fn ($q) => $rode($q)->where('bookings.dropped_off_at', '>=', now()->subDays(2)))
                ->orWhereExists(fn ($q) => $q->from('achievements as a')->where('a.audience', 'PASSENGER')->where('a.is_active', true)
                    ->whereNotExists(fn ($q) => $q->from('user_achievements as ua')->whereColumn('ua.achievement_id', 'a.id')->whereColumn('ua.user_id', 'users.id'))));

        $checked = $earned = 0;
        foreach ([$drivers, $passengers] as $people) {
            foreach ($people->lazyById(200) as $user) {
                $checked++;
                $earned += rescue(fn () => $this->check($user)->count(), 0);
            }
        }

        return ['checked' => $checked, 'earned' => $earned, 'paid' => $paid];
    }

    /**
     * GET /me/achievements: badges earned, in progress and not started.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        if (! self::enabled()) {
            return ['enabled' => false, 'earned' => 0, 'badges' => []];
        }
        $this->check($user);
        $rows = UserAchievement::with('achievement')->where('user_id', $user->id)->get()->keyBy('achievement_id');
        // An earned badge stays even when it is switched off later.
        $badges = $this->badgesFor($user)->concat($rows->whereNotNull('earned_at')->pluck('achievement'))->unique('id')->sortBy('sort_order')->values();

        return [
            'enabled' => true,
            'earned' => $rows->whereNotNull('earned_at')->count(),
            'badges' => $badges->map(function (Achievement $badge) use ($rows, $user) {
                $row = $rows->get($badge->id);
                $earned = $row?->earned_at !== null;

                return [
                    'id' => $badge->id, 'name' => $badge->name, 'icon' => $badge->icon, 'description' => $badge->describe($user),
                    'progress' => $earned ? $badge->target : (int) $row?->progress, 'target' => $badge->target,
                    'earned_at' => $row?->earned_at?->toIso8601String(), 'is_new' => $earned && $row->seen_at === null,
                    'reward' => $earned
                        ? Achievement::rewardText($row->reward_type, $row->reward_amount, $user)
                        : Achievement::rewardText($badge->reward_type, $badge->reward_amount, $user),
                    'reward_status' => $earned ? $row->reward_status : null,
                ];
            })->all(),
        ];
    }

    public function markSeen(User $user): void
    {
        UserAchievement::where('user_id', $user->id)->whereNotNull('earned_at')->whereNull('seen_at')->update(['seen_at' => now()]);
    }
}
