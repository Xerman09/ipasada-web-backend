<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\DriverIncentive;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\IncentiveAward;
use App\Models\Town;
use App\Models\User;
use App\Models\UserAchievement;
use App\Models\WalletTransaction;
use App\Support\Text;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 22, driver incentives. Checked each time a passenger is dropped off:
 *  - BOOST: a set amount extra for each passenger dropped off while the boost is on (peak hours,
 *    or a rainy afternoon an admin switches on);
 *  - GOAL: a bonus once the driver drops off N passengers in a day or a week (Monday to Sunday);
 *  - STREAK: a bonus for reaching N passengers a day for several days in a row.
 *
 * Each bonus is earned once per period (the unique key on incentive_awards). iPasada-funded
 * bonuses are credited to the driver's wallet straight away; TODA-funded ones are paid in cash by
 * the TODA, which marks them paid in the portal.
 */
class IncentiveService
{
    public function __construct(private readonly PushNotificationService $push, private readonly ActivityLoggerService $logger, private readonly RewardBudgetService $budget) {}

    /** @return list<string> the TODAs the driver currently drives for */
    public function todaIdsOf(string $driverId): array
    {
        return DriverTodaMembership::where('driver_id', $driverId)->where('is_active', true)->pluck('toda_id')->unique()->values()->all();
    }

    /** @return Collection<int, IncentiveAward> bonuses earned by this drop-off */
    public function onDropOff(Booking $booking): Collection
    {
        $booking->loadMissing('trip:id,driver_id');
        $driverId = $booking->trip?->driver_id;
        if (! $driverId || $booking->status !== 'COMPLETED') {
            return collect();
        }
        $at = CarbonImmutable::instance($booking->dropped_off_at ?? now())->timezone(config('app.timezone'));
        $todaIds = $this->todaIdsOf($driverId);
        $incentives = DriverIncentive::forTodas($todaIds)->where('is_active', true)->where('starts_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at))->get();
        $toda = $todaIds[0] ?? null;
        $awards = collect();

        foreach ($incentives->where('kind', 'BOOST') as $boost) {
            if ($boost->boostsAt($at)) {
                $awards->push($this->award($boost, $driverId, $boost->toda_id ?? $toda, 'B:'.$booking->id, $booking->id));
            }
        }

        $goals = $incentives->whereIn('kind', ['GOAL', 'STREAK']);
        if ($goals->isNotEmpty()) {
            $longest = max(7, (int) $goals->max('streak_days'));
            $byDay = $this->passengersByDay($driverId, $at->subDays($longest + 6)->startOfDay(), $at);
            foreach ($goals as $goal) {
                $key = $this->earnedKey($goal, $driverId, $byDay, $at);
                if ($key) {
                    $awards->push($this->award($goal, $driverId, $goal->toda_id ?? $toda, $key, $booking->id));
                }
            }
        }

        return $awards->filter()->values();
    }

    /**
     * Phase 38.6: rides with the same app passenger that count toward goals and streaks in a day.
     * Stops a driver and a friend booking short rides back and forth to reach a goal. Walk-ins and
     * texts share one account, so each of those counts.
     */
    public const GOAL_RIDES_PER_PASSENGER = 2;

    /**
     * Passengers dropped off per Philippine day, at most GOAL_RIDES_PER_PASSENGER per app passenger.
     *
     * @param  bool  $errandsOnly  Phase 42: only pabili and padala
     * @return array<string, int> Y-m-d => count
     */
    public function passengersByDay(string $driverId, \DateTimeInterface $from, \DateTimeInterface $to, bool $errandsOnly = false): array
    {
        $perPassenger = DB::table('bookings')->join('trips', 'trips.id', '=', 'bookings.trip_id')
            ->where('trips.driver_id', $driverId)->where('bookings.status', 'COMPLETED')->where('bookings.is_delete', false)
            ->whereBetween('bookings.dropped_off_at', [$from, $to])
            ->when($errandsOnly, fn ($q) => $q->join('errands', 'errands.booking_id', '=', 'bookings.id'))
            ->selectRaw("DATE(bookings.dropped_off_at) AS k, CASE WHEN COALESCE(bookings.booking_channel, 'APP') = 'APP' THEN bookings.passenger_id ELSE bookings.id END AS who, COUNT(*) AS n")
            ->groupBy('k', 'who');

        return DB::query()->fromSub($perPassenger, 'p')->groupBy('k')
            ->selectRaw('k, SUM(LEAST(n, ?)) AS n', [self::GOAL_RIDES_PER_PASSENGER])->pluck('n', 'k')
            ->map(fn ($n) => (int) $n)->all();
    }

    /** The period key when this goal or streak is reached at $at and not yet paid, else null. */
    private function earnedKey(DriverIncentive $goal, string $driverId, array $byDay, CarbonImmutable $at): ?string
    {
        $today = $at->toDateString();
        if ($goal->kind === 'GOAL') {
            [$from, $key] = $goal->period === 'WEEK' ? [$at->startOfWeek(), 'W:'.$at->format('o-\WW')] : [$at->startOfDay(), 'D:'.$today];
            $done = $this->sumDays($byDay, $from, $at);

            return $done >= $goal->target_rides ? $key : null;
        }

        // STREAK: today and the days before it each reached the daily goal, with no streak bonus in that run.
        $run = $this->streakRun($goal, $driverId, $byDay, $at);

        return $run >= $goal->streak_days ? 'S:'.$today : null;
    }

    /** Days in a row, ending today, that reached the daily goal since the last streak bonus. */
    public function streakRun(DriverIncentive $goal, string $driverId, array $byDay, CarbonImmutable $at): int
    {
        $last = IncentiveAward::where('incentive_id', $goal->id)->where('driver_id', $driverId)->latest()->value('period_key');
        $lastDay = $last ? substr($last, 2) : null;
        $run = 0;
        for ($d = $at; $run < $goal->streak_days; $d = $d->subDay()) {
            $key = $d->toDateString();
            if (($lastDay && $key <= $lastDay) || ($byDay[$key] ?? 0) < $goal->target_rides || $d->lt($goal->starts_at->copy()->startOfDay())) {
                break;
            }
            $run++;
        }

        return $run;
    }

    private function sumDays(array $byDay, CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) collect($byDay)->filter(fn ($n, $day) => $day >= $from->toDateString() && $day <= $to->toDateString())->sum();
    }

    /** Records the bonus once; iPasada's is credited to the wallet. Null when already earned. */
    private function award(DriverIncentive $incentive, string $driverId, ?string $todaId, string $key, ?string $bookingId): ?IncentiveAward
    {
        if (IncentiveAward::where(['incentive_id' => $incentive->id, 'driver_id' => $driverId, 'period_key' => $key])->exists()) {
            return null;
        }
        // Phase 38.4: iPasada's bonus budget for the month is used up (TODA-funded bonuses go on).
        $town = Town::ofToda($todaId);
        if ($incentive->funded_by === 'IPASADA' && $this->budget->reached('BONUSES', $town)) {
            return null;
        }

        try {
            $award = DB::transaction(function () use ($incentive, $driverId, $todaId, $key, $bookingId) {
                $award = IncentiveAward::create([
                    'incentive_id' => $incentive->id, 'driver_id' => $driverId, 'toda_id' => $todaId, 'period_key' => $key,
                    'amount' => $incentive->amount, 'funded_by' => $incentive->funded_by, 'booking_id' => $bookingId,
                ]);
                if ($incentive->funded_by === 'IPASADA') {
                    $wallet = DriverWallet::firstOrCreate(['driver_id' => $driverId], ['balance' => 0, 'is_locked' => false]);
                    $wallet = DriverWallet::whereKey($wallet->id)->lockForUpdate()->first();
                    $wallet->balance = round((float) $wallet->balance + (float) $incentive->amount, 2);
                    if ($wallet->balance >= 0) {
                        $wallet->is_locked = false;
                    }
                    $wallet->save();
                    $tx = WalletTransaction::create([
                        'wallet_id' => $wallet->id, 'amount' => $incentive->amount, 'type' => 'INCENTIVE', 'source' => 'SYSTEM',
                        'reference_id' => $award->id, 'description' => 'Bonus: '.$incentive->name,
                    ]);
                    $award->update(['wallet_transaction_id' => $tx->id, 'paid_at' => now()]);
                }

                return $award;
            });
        } catch (UniqueConstraintViolationException) {
            return null;   // the same drop-off was counted twice at once
        }

        $this->logger->log('incentive_awarded', $award, null, ['incentive_id' => $incentive->id, 'kind' => $incentive->kind, 'amount' => (float) $incentive->amount]);
        if ($incentive->funded_by === 'IPASADA') {
            $this->budget->afterSpend('BONUSES', $town);
        }
        if ($incentive->kind !== 'BOOST') {
            $peso = '₱'.number_format((float) $incentive->amount, 2);
            rescue(function () use ($driverId, $incentive, $peso) {
                $u = User::findOrFail($driverId);
                $this->push->send($u, Text::for($u, 'Bonus earned'), Text::for($u, $incentive->funded_by === 'IPASADA'
                    ? '{amount} for “{name}” was added to your wallet.'
                    : 'You earned {amount} for “{name}”. Your TODA pays it in cash.', ['amount' => $peso, 'name' => $incentive->name]), ['type' => 'INCENTIVE']);
            }, report: false);
        }

        return $award;
    }

    /**
     * The rider app's bonus card: running goals and streaks with progress, boosts, and recent bonuses.
     *
     * @return array<string, mixed>
     */
    public function progressFor(User $driver): array
    {
        $now = CarbonImmutable::now();
        $running = DriverIncentive::forTodas($this->todaIdsOf($driver->id))->running()->orderBy('kind')->orderByDesc('amount')->get();
        $byDay = $this->passengersByDay($driver->id, $now->subDays(max(7, (int) $running->max('streak_days')) + 6)->startOfDay(), $now);
        $earned = IncentiveAward::where('driver_id', $driver->id)->whereIn('incentive_id', $running->pluck('id'))
            ->where('created_at', '>=', $now->startOfWeek())->get(['incentive_id', 'period_key']);

        $goals = $running->whereIn('kind', ['GOAL', 'STREAK'])->map(function (DriverIncentive $g) use ($byDay, $now, $earned, $driver) {
            $week = $g->kind === 'GOAL' && $g->period === 'WEEK';
            $done = $week ? $this->sumDays($byDay, $now->startOfWeek(), $now) : ($byDay[$now->toDateString()] ?? 0);
            $key = $g->kind === 'GOAL' ? ($week ? 'W:'.$now->format('o-\WW') : 'D:'.$now->toDateString()) : 'S:'.$now->toDateString();
            $streak = $g->kind === 'STREAK' ? $this->streakRun($g, $driver->id, $byDay, $now) : null;
            if ($g->kind === 'STREAK' && $streak === 0 && ($byDay[$now->toDateString()] ?? 0) < $g->target_rides) {
                // Today is still open, so count the run up to yesterday.
                $streak = $this->streakRun($g, $driver->id, $byDay, $now->subDay()->endOfDay());
            }

            return [
                'id' => $g->id, 'kind' => $g->kind, 'name' => $g->name, 'description' => $g->describe(),
                'amount' => (float) $g->amount, 'funded_by' => $g->funded_by, 'period' => $g->kind === 'GOAL' ? $g->period : 'DAY',
                'target' => $g->target_rides, 'done' => min($done, $g->target_rides), 'remaining' => max(0, $g->target_rides - $done),
                'earned' => $earned->contains(fn ($a) => $a->incentive_id === $g->id && $a->period_key === $key),
                'streak_days' => $g->streak_days, 'streak_run' => $streak,
                'ends_at' => $g->ends_at?->toIso8601String(),
            ];
        })->values();

        $boosts = $running->where('kind', 'BOOST')->map(fn (DriverIncentive $b) => [
            'id' => $b->id, 'name' => $b->name, 'description' => $b->describe(), 'amount' => (float) $b->amount,
            'funded_by' => $b->funded_by, 'on_now' => $b->boostsAt($now), 'ends_at' => $b->ends_at?->toIso8601String(),
        ])->values();

        $recent = IncentiveAward::with('incentive:id,name,kind')->where('driver_id', $driver->id)->latest()->limit(20)->get();
        // Phase 42: wallet credit for badges is a bonus too.
        $badges = UserAchievement::where('user_id', $driver->id)->where('reward_type', 'WALLET')->where('reward_status', 'PAID');
        $recentBadges = (clone $badges)->with('achievement:id,name')->latest('reward_paid_at')->limit(20)->get();

        return [
            'goals' => $goals,
            'boosts' => $boosts,
            'week_total' => round((float) IncentiveAward::where('driver_id', $driver->id)->where('created_at', '>=', $now->startOfWeek())->sum('amount')
                + (float) (clone $badges)->where('reward_paid_at', '>=', $now->startOfWeek())->sum('reward_amount'), 2),
            'recent' => $recent->toBase()->map(fn (IncentiveAward $a) => [
                'id' => $a->id, 'name' => $a->incentive?->name, 'kind' => $a->incentive?->kind, 'amount' => (float) $a->amount,
                'funded_by' => $a->funded_by, 'paid' => $a->paid_at !== null, 'created_at' => $a->created_at->toIso8601String(),
            ])->concat($recentBadges->toBase()->map(fn (UserAchievement $b) => [
                'id' => $b->id, 'name' => 'Badge: '.$b->achievement->name, 'kind' => null, 'amount' => (float) $b->reward_amount,
                'funded_by' => 'IPASADA', 'paid' => true, 'created_at' => $b->reward_paid_at->toIso8601String(),
            ]))->sortByDesc('created_at')->take(20)->values(),
        ];
    }

    /** A TODA marks a cash bonus paid. */
    public function markPaid(IncentiveAward $award, User $by): void
    {
        abort_if($award->funded_by !== 'TODA' || $award->paid_at, 409, 'This bonus is already paid.');
        $award->update(['paid_at' => now(), 'paid_by' => $by->id]);
        $this->logger->log('incentive_paid', $award, null, ['amount' => (float) $award->amount]);
    }
}
