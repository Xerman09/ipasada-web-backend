<?php

namespace App\Services;

use App\Models\AdCampaign;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Ad analytics from the passenger app's events. Counts are rolled up per ad and day (hourly for
 * the last few days, since phones can send events up to 48 hours late), and reports read only the
 * rolled-up counts. Totals only: no report names a passenger, their number or where they were.
 */
class AdAnalyticsService
{
    /** A tap on the same ad within this many minutes of a counted tap is not counted. */
    public const TAP_REPEAT_MINUTES = 10;

    /** A view of the same ad in the same spot within this many seconds is a redraw, not a view. */
    public const VIEW_REPEAT_SECONDS = 20;

    /** Days whose taps pass max(this, 3 x the usual day) are shown as unusual. */
    public const SPIKE_MIN_TAPS = 20;

    /** Campaigns need this many views before they are ranked best or worst. */
    public const RANK_MIN_VIEWS = 100;

    public const LAST_ROLLUP_KEY = 'ads:rollup:last-run';

    /**
     * Mark events that must not count: repeated taps, redraws and views past the daily cap.
     * Called right after a batch is stored, for the users in it.
     */
    public function markUncounted(array $userIds, Carbon $since): int
    {
        $marked = 0;
        $caps = AdCampaign::withoutGlobalScopes()->pluck('daily_cap', 'id');
        $events = DB::table('ad_events')->whereIn('user_id', $userIds)->whereIn('type', ['VIEW', 'TAP'])
            ->where('occurred_at', '>=', $since->copy()->startOfDay())
            ->orderBy('occurred_at')->orderBy('id')
            ->get(['id', 'user_id', 'ad_campaign_id', 'type', 'placement', 'occurred_at', 'is_counted']);

        $lastTap = [];
        $lastView = [];
        $views = [];
        $off = [];
        foreach ($events as $e) {
            $at = Carbon::parse($e->occurred_at);
            $key = $e->user_id.'|'.$e->ad_campaign_id;
            $counted = true;
            if ($e->type === 'TAP') {
                if (isset($lastTap[$key]) && $lastTap[$key]->diffInMinutes($at) < self::TAP_REPEAT_MINUTES) {
                    $counted = false;
                } else {
                    $lastTap[$key] = $at;
                }
            } else {
                $day = $key.'|'.$at->toDateString();
                $spot = $key.'|'.$e->placement;
                if (isset($lastView[$spot]) && $lastView[$spot]->diffInSeconds($at) < self::VIEW_REPEAT_SECONDS) {
                    $counted = false;
                } elseif (($views[$day] ?? 0) >= ($caps[$e->ad_campaign_id] ?? 3)) {
                    $counted = false;
                } else {
                    $views[$day] = ($views[$day] ?? 0) + 1;
                    $lastView[$spot] = $at;
                }
            }
            if (! $counted && $e->is_counted) {
                $off[] = $e->id;
            }
        }
        foreach (array_chunk($off, 500) as $ids) {
            $marked += DB::table('ad_events')->whereIn('id', $ids)->update(['is_counted' => false]);
        }

        return $marked;
    }

    /** Rebuild one day's counts from the raw events (safe to run again). */
    public function rollupDay(Carbon $day): int
    {
        $from = $day->copy()->startOfDay();
        $to = $day->copy()->endOfDay();
        $date = $from->toDateString();

        $rows = DB::table('ad_events')->whereBetween('occurred_at', [$from, $to])
            ->selectRaw("ad_campaign_id, placement, toda_id, town,
                SUM(type = 'VIEW' AND is_counted) AS views,
                SUM(type = 'TAP' AND is_counted) AS taps,
                SUM(type = 'HIDE') AS hides,
                SUM(type = 'TAP' AND NOT is_counted) AS blocked_taps")
            ->groupBy('ad_campaign_id', 'placement', 'toda_id', 'town')->get();

        $reach = DB::table('ad_events as e')->whereBetween('e.occurred_at', [$from, $to])->where('e.type', 'VIEW')->where('e.is_counted', true)->whereNotNull('e.user_id')
            ->selectRaw('e.ad_campaign_id, COUNT(DISTINCT e.user_id) AS reach,
                COUNT(DISTINCT CASE WHEN NOT EXISTS (
                    SELECT 1 FROM ad_events p WHERE p.ad_campaign_id = e.ad_campaign_id AND p.user_id = e.user_id
                    AND p.type = \'VIEW\' AND p.is_counted = 1 AND p.occurred_at < ?) THEN e.user_id END) AS new_reach', [$from])
            ->groupBy('e.ad_campaign_id')->get()->keyBy('ad_campaign_id');

        $caps = AdCampaign::withoutGlobalScopes()->pluck('daily_cap', 'id');
        $capped = DB::table('ad_events')->whereBetween('occurred_at', [$from, $to])->where('type', 'VIEW')->where('is_counted', true)->whereNotNull('user_id')
            ->selectRaw('ad_campaign_id, user_id, COUNT(*) AS n')->groupBy('ad_campaign_id', 'user_id')->get()
            ->filter(fn ($r) => $r->n >= ($caps[$r->ad_campaign_id] ?? PHP_INT_MAX))
            ->countBy('ad_campaign_id');

        DB::transaction(function () use ($date, $rows, $reach, $capped) {
            DB::table('ad_daily_stats')->where('day', $date)->delete();
            DB::table('ad_daily_reach')->where('day', $date)->delete();
            $now = now();
            DB::table('ad_daily_stats')->insert($rows->map(fn ($r) => [
                'ad_campaign_id' => $r->ad_campaign_id, 'day' => $date, 'placement' => $r->placement, 'toda_id' => $r->toda_id, 'town' => $r->town,
                'views' => (int) $r->views, 'taps' => (int) $r->taps, 'hides' => (int) $r->hides, 'blocked_taps' => (int) $r->blocked_taps,
                'created_at' => $now, 'updated_at' => $now,
            ])->all());
            DB::table('ad_daily_reach')->insert($reach->map(fn ($r) => [
                'ad_campaign_id' => $r->ad_campaign_id, 'day' => $date, 'reach' => (int) $r->reach, 'new_reach' => (int) $r->new_reach,
                'capped' => (int) ($capped[$r->ad_campaign_id] ?? 0), 'created_at' => $now, 'updated_at' => $now,
            ])->values()->all());
        });

        return $rows->count();
    }

    /** Today and the two days before (late events). Run hourly and from the "Refresh" button. */
    public function rollupRecent(): void
    {
        foreach ([2, 1, 0] as $back) {
            $this->rollupDay(today()->subDays($back));
        }
        Cache::forever(self::LAST_ROLLUP_KEY, now()->toIso8601String());
    }

    public static function lastRollup(): ?Carbon
    {
        $at = Cache::get(self::LAST_ROLLUP_KEY);

        return $at ? Carbon::parse($at) : null;
    }

    /** Everything the campaign page and the advertiser report show. */
    public function campaign(AdCampaign $c): array
    {
        $stats = DB::table('ad_daily_stats')->where('ad_campaign_id', $c->id);
        $reach = DB::table('ad_daily_reach')->where('ad_campaign_id', $c->id)->orderBy('day')->get()->keyBy('day');

        $byDay = (clone $stats)->selectRaw('day, SUM(views) AS views, SUM(taps) AS taps, SUM(hides) AS hides, SUM(blocked_taps) AS blocked_taps')
            ->groupBy('day')->orderBy('day')->get()
            ->map(fn ($r) => $this->withRates($r, ['day' => (string) $r->day, 'reach' => (int) ($reach[(string) $r->day]->reach ?? 0), 'capped' => (int) ($reach[(string) $r->day]->capped ?? 0)]));

        $totals = $this->withRates((object) [
            'views' => $byDay->sum('views'), 'taps' => $byDay->sum('taps'), 'hides' => $byDay->sum('hides'), 'blocked_taps' => $byDay->sum('blocked_taps'),
        ], ['reach' => (int) $reach->sum('new_reach')]);

        $byPlacement = (clone $stats)->selectRaw('placement, SUM(views) AS views, SUM(taps) AS taps, SUM(hides) AS hides')
            ->groupBy('placement')->orderByDesc('views')->get()
            ->map(fn ($r) => $this->withRates($r, ['label' => AdCampaign::PLACEMENTS[$r->placement] ?? $r->placement]));

        $byArea = (clone $stats)->leftJoin('todas', 'todas.id', '=', 'ad_daily_stats.toda_id')
            ->selectRaw("COALESCE(todas.code, 'Outside TODA areas') AS toda, COALESCE(ad_daily_stats.town, '') AS town, SUM(views) AS views, SUM(taps) AS taps, SUM(hides) AS hides")
            ->groupBy('toda', 'town')->orderByDesc('views')->get()
            ->map(fn ($r) => $this->withRates($r));

        $today = $byDay->firstWhere('day', today()->toDateString());

        return [
            'totals' => $totals,
            'by_day' => $byDay->values(),
            'by_placement' => $byPlacement->values(),
            'by_area' => $byArea->values(),
            'today' => $today,
            'spikes' => $this->spikes($byDay),
        ];
    }

    /** Live campaigns with the last 7 days, the best and worst by tap rate, and those ending soon. */
    public function overview(): array
    {
        $from = today()->subDays(6)->toDateString();
        $week = DB::table('ad_daily_stats')->where('day', '>=', $from)
            ->selectRaw('ad_campaign_id, SUM(views) AS views, SUM(taps) AS taps, SUM(hides) AS hides')->groupBy('ad_campaign_id')->get()->keyBy('ad_campaign_id');
        $weekReach = DB::table('ad_daily_reach')->where('day', '>=', $from)->selectRaw('ad_campaign_id, SUM(reach) AS reach')->groupBy('ad_campaign_id')->pluck('reach', 'ad_campaign_id');
        $life = DB::table('ad_daily_stats')->selectRaw('ad_campaign_id, SUM(views) AS views, SUM(taps) AS taps')->groupBy('ad_campaign_id')->get()->keyBy('ad_campaign_id');

        $live = AdCampaign::live()->with('advertiser:id,business_name')->orderByDesc('priority')->get()
            ->map(fn (AdCampaign $c) => ['campaign' => $c, 'week' => $this->withRates($week[$c->id] ?? (object) ['views' => 0, 'taps' => 0, 'hides' => 0], ['reach_days' => (int) ($weekReach[$c->id] ?? 0)])]);

        $ranked = AdCampaign::with('advertiser:id,business_name')->whereIn('id', $life->filter(fn ($r) => $r->views >= self::RANK_MIN_VIEWS)->keys())->get()
            ->map(fn (AdCampaign $c) => ['campaign' => $c, 'life' => $this->withRates($life[$c->id])])
            ->sortByDesc(fn ($r) => $r['life']['ctr'])->values();

        $totals = $this->withRates((object) ['views' => $week->sum('views'), 'taps' => $week->sum('taps'), 'hides' => $week->sum('hides')]);

        return [
            'live' => $live,
            'best' => $ranked->take(3),
            'worst' => $ranked->count() > 3 ? $ranked->reverse()->take(3)->values() : collect(),
            'ending' => AdCampaign::whereIn('status', ['APPROVED', 'PAUSED'])->whereDate('ends_on', '>=', today())->whereDate('ends_on', '<=', today()->addDays(7))
                ->with('advertiser:id,business_name')->orderBy('ends_on')->get(),
            'week' => $totals,
            'last_rollup' => self::lastRollup(),
        ];
    }

    /** The advertiser report as CSV rows: totals only. */
    public function csvRows(AdCampaign $c): array
    {
        $r = $this->campaign($c);
        $rows = [
            ['iPasada ad report'],
            ['Campaign', $c->name], ['Advertiser', $c->advertiser?->business_name], ['Headline', $c->title],
            ['Dates', $c->starts_on->toDateString().' to '.$c->ends_on->toDateString()],
            [],
            ['Totals', 'Views', 'Passengers reached', 'Taps', 'Tap rate %', 'Hidden'],
            ['All days', $r['totals']['views'], $r['totals']['reach'], $r['totals']['taps'], $r['totals']['ctr'], $r['totals']['hides']],
            [],
            ['Day', 'Views', 'Passengers reached', 'Taps', 'Tap rate %', 'Hidden'],
        ];
        foreach ($r['by_day'] as $d) {
            $rows[] = [$d['day'], $d['views'], $d['reach'], $d['taps'], $d['ctr'], $d['hides']];
        }
        $rows[] = [];
        $rows[] = ['Spot in the app', 'Views', '', 'Taps', 'Tap rate %', 'Hidden'];
        foreach ($r['by_placement'] as $p) {
            $rows[] = [$p['label'], $p['views'], '', $p['taps'], $p['ctr'], $p['hides']];
        }
        $rows[] = [];
        $rows[] = ['Area (TODA)', 'Town', 'Views', 'Taps', 'Tap rate %', 'Hidden'];
        foreach ($r['by_area'] as $a) {
            $rows[] = [$a['toda'], $a['town'], $a['views'], $a['taps'], $a['ctr'], $a['hides']];
        }
        $rows[] = [];
        $rows[] = ['Counts only. Repeated taps within '.self::TAP_REPEAT_MINUTES.' minutes and views past the daily limit are not counted. No passenger details are included.'];

        return $rows;
    }

    private function withRates(object $r, array $extra = []): array
    {
        $views = (int) $r->views;
        $taps = (int) $r->taps;

        return array_merge((array) $r, [
            'views' => $views, 'taps' => $taps, 'hides' => (int) ($r->hides ?? 0),
            'ctr' => $views > 0 ? round($taps / $views * 100, 1) : 0.0,
        ], $extra);
    }

    /** Days with far more taps than usual: worth a look for click fraud. */
    private function spikes(Collection $byDay): Collection
    {
        $taps = $byDay->pluck('taps')->sort()->values();
        if ($taps->count() < 3) {
            return collect();
        }
        $usual = max(1, (int) $taps->median());
        $limit = max(self::SPIKE_MIN_TAPS, 3 * $usual);

        return $byDay->filter(fn ($d) => $d['taps'] >= $limit || $d['blocked_taps'] >= self::SPIKE_MIN_TAPS)
            ->map(fn ($d) => $d + ['usual' => $usual])->values();
    }
}
