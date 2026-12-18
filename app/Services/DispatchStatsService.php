<?php

namespace App\Services;

use App\Models\DispatchMiss;
use App\Models\SystemConfiguration;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phase 32.3: how well dispatch is doing, by town and by hour of the day (Manila time, the app's
 * timezone). For each group:
 * - requests: rides asked for (bookings made, plus refusals because nobody was waiting);
 * - no_driver: rides that found no driver (nobody waiting, or nobody accepted);
 * - first_offer_s / accept_s: average seconds from booking to the first offer and to a driver
 *   accepting;
 * - timed_out: offers a driver let run out.
 */
class DispatchStatsService
{
    public const DAYS = 7;

    /**
     * @param  Collection<int, string>|null  $towns  limit to these towns (null = every town)
     * @return Collection one row per town, busiest first
     */
    public function byTown(?Collection $towns, int $days = self::DAYS): Collection
    {
        return $this->byTownSince(now()->subDays($days), $towns);
    }

    /**
     * Per town since a moment, e.g. the last hour for the dispatch alerts (32.4).
     *
     * @param  Collection<int, string>|null  $towns
     */
    public function byTownSince(CarbonInterface $since, ?Collection $towns = null): Collection
    {
        return $this->rows('todas.lgu_municipality', $towns, null, $since)
            ->map(fn (array $r) => $r + ['timed_out_rate' => $r['offers'] ? round($r['timed_out'] / $r['offers'] * 100, 1) : 0.0])
            ->sortByDesc('requests')->values();
    }

    /**
     * @param  Collection<int, string>|null  $towns
     * @return Collection one row per hour that had requests, 0 to 23
     */
    public function byHour(?Collection $towns, ?string $town = null, int $days = self::DAYS): Collection
    {
        return $this->rows('HOUR(%s.created_at)', $towns, $town, now()->subDays($days))
            ->map(fn (array $r) => ['key' => (int) $r['key']] + $r)
            ->sortBy('key')->values();
    }

    /**
     * Phase 32.4: towns where, in the last hour, too many rides found no driver or too many offers
     * timed out. The limits are in Configuration (0 turns an alert off), and a town needs
     * DISPATCH_ALERT_MIN_RIDES rides in the hour first, so one or two unlucky rides never alert.
     *
     * @return list<array{key: string, subject: string, body: string}>
     */
    public function alerts(): array
    {
        $setting = fn (string $key, int $default) => (int) (SystemConfiguration::where('key', $key)->value('value') ?? $default);
        $noDriverLimit = $setting('DISPATCH_ALERT_NO_DRIVER_PERCENT', 25);
        $timeoutLimit = $setting('DISPATCH_ALERT_TIMEOUT_PERCENT', 50);
        $minRides = max(1, $setting('DISPATCH_ALERT_MIN_RIDES', 5));

        $alerts = [];
        foreach ($this->byTownSince(now()->subHour()) as $r) {
            if ($r['requests'] < $minRides) {
                continue;
            }
            $town = (string) $r['key'];
            if ($noDriverLimit > 0 && $r['no_driver_rate'] >= $noDriverLimit) {
                $alerts[] = ['key' => 'dispatch-no-driver-'.Str::slug($town),
                    'subject' => "{$town}: {$r['no_driver_rate']}% of rides found no driver",
                    'body' => "In the last hour, {$r['no_driver']} of {$r['requests']} rides in {$town} found no driver (the limit is {$noDriverLimit}%).\n"
                        .'Check that drivers are online at the terminals, or ask the TODAs to send more.'];
            }
            if ($timeoutLimit > 0 && $r['offers'] >= $minRides && $r['timed_out_rate'] >= $timeoutLimit) {
                $alerts[] = ['key' => 'dispatch-timeouts-'.Str::slug($town),
                    'subject' => "{$town}: {$r['timed_out_rate']}% of ride offers timed out",
                    'body' => "In the last hour, drivers in {$town} let {$r['timed_out']} of {$r['offers']} ride offers run out (the limit is {$timeoutLimit}%).\n"
                        .'Drivers may be in the line but away from their phones, or their app may not be getting offers.'];
            }
        }

        return $alerts;
    }

    /** Totals for the page's summary line. */
    public function totals(?Collection $towns, int $days = self::DAYS): array
    {
        $rows = $this->byTown($towns, $days);
        $requests = (int) $rows->sum('requests');

        return [
            'requests' => $requests,
            'no_driver' => (int) $rows->sum('no_driver'),
            'timed_out' => (int) $rows->sum('timed_out'),
            'offers' => (int) $rows->sum('offers'),
            'no_driver_rate' => $requests ? round($rows->sum('no_driver') / $requests * 100, 1) : 0.0,
        ];
    }

    /**
     * Phase 36.6: the last N days against the N days before, for the whole of the admin's towns, so
     * a change to dispatch (the wheelchair wait, a new queue rule) can be judged by its numbers.
     *
     * @param  Collection<int, string>|null  $towns
     * @return array{current: array<string, mixed>, previous: array<string, mixed>}
     */
    public function comparison(?Collection $towns, int $days = self::DAYS): array
    {
        $mid = now()->subDays($days);
        $empty = ['key' => 'all', 'requests' => 0, 'no_driver' => 0, 'no_driver_rate' => 0.0, 'offers' => 0, 'timed_out' => 0, 'first_offer_s' => null, 'accept_s' => null];
        $window = fn (CarbonInterface $since, ?CarbonInterface $until) => $this->rows("'all'", $towns, null, $since, $until)->first() ?? $empty;

        return ['current' => $window($mid, null), 'previous' => $window($mid->copy()->subDays($days), $mid)];
    }

    private function rows(string $groupBy, ?Collection $towns, ?string $town, CarbonInterface $since, ?CarbonInterface $until = null): Collection
    {
        $scope = function ($query) use ($towns, $town) {
            $query->when($towns !== null, fn ($q) => $q->whereIn('todas.lgu_municipality', $towns))
                ->when($town !== null, fn ($q) => $q->where('todas.lgu_municipality', $town));
        };
        $group = fn (string $table) => DB::raw(sprintf($groupBy, $table).' as grp');

        // One row per booking with its offers summed up, then grouped.
        $offers = DB::table('dispatch_logs')->select('booking_id')
            ->selectRaw('MIN(offered_at) as first_offer, COUNT(*) as offers')
            ->selectRaw("SUM(outcome = 'TIMEOUT') as timed_out")
            ->selectRaw("MIN(CASE WHEN outcome = 'ACCEPTED' THEN responded_at END) as accepted_at")
            ->groupBy('booking_id');

        $bookings = DB::table('bookings')
            ->join('todas', 'todas.id', '=', 'bookings.toda_id')
            ->leftJoinSub($offers, 'o', 'o.booking_id', '=', 'bookings.id')
            ->where('bookings.created_at', '>=', $since)
            ->when($until, fn ($q, $u) => $q->where('bookings.created_at', '<', $u))
            ->tap($scope)
            ->groupBy('grp')
            ->select($group('bookings'))
            ->selectRaw('COUNT(*) as booked')
            ->selectRaw('COALESCE(SUM(o.offers), 0) as offers')
            ->selectRaw('COALESCE(SUM(o.timed_out), 0) as timed_out')
            ->selectRaw('AVG(TIMESTAMPDIFF(SECOND, bookings.created_at, o.first_offer)) as first_offer_s')
            ->selectRaw('AVG(TIMESTAMPDIFF(SECOND, bookings.created_at, o.accepted_at)) as accept_s')
            ->get()->keyBy('grp');

        $misses = DB::table('dispatch_misses')
            ->join('todas', 'todas.id', '=', 'dispatch_misses.toda_id')
            ->where('dispatch_misses.created_at', '>=', $since)
            ->when($until, fn ($q, $u) => $q->where('dispatch_misses.created_at', '<', $u))
            ->tap($scope)
            ->groupBy('grp')
            ->select($group('dispatch_misses'))
            ->selectRaw('COUNT(*) as no_driver')
            ->selectRaw('SUM(reason = ?) as none_waiting', [DispatchMiss::NONE_WAITING])
            ->get()->keyBy('grp');

        return $bookings->keys()->merge($misses->keys())->unique()->map(function ($key) use ($bookings, $misses) {
            $b = $bookings->get($key);
            $m = $misses->get($key);
            // A refusal because nobody was waiting made no booking, so it is a request on top.
            $requests = (int) ($b->booked ?? 0) + (int) ($m->none_waiting ?? 0);
            $noDriver = (int) ($m->no_driver ?? 0);

            return [
                'key' => $key,
                'requests' => $requests,
                'no_driver' => $noDriver,
                'no_driver_rate' => $requests ? round($noDriver / $requests * 100, 1) : 0.0,
                'offers' => (int) ($b->offers ?? 0),
                'timed_out' => (int) ($b->timed_out ?? 0),
                'first_offer_s' => isset($b->first_offer_s) ? (int) round((float) $b->first_offer_s) : null,
                'accept_s' => isset($b->accept_s) ? (int) round((float) $b->accept_s) : null,
            ];
        })->values();
    }
}
