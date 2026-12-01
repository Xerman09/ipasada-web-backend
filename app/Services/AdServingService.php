<?php

namespace App\Services;

use App\Models\AdCampaign;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Picks the ad a passenger sees in one spot of the app, and records what they did with it.
 *
 * An ad is eligible when it is live (approved, inside its dates and hours), its advertiser is on,
 * it is for this spot, its targeting matches the passenger's area (TODA or town of where they
 * are), it was not hidden today by this passenger, and they have not reached its daily cap.
 * Higher priority wins; among equals, the one this passenger saw least today, then at random.
 *
 * Passengers who turned promos off see ads only on the Ride tab.
 */
class AdServingService
{
    public const PROMOS_OFF_PLACEMENTS = ['RIDE_HOME'];

    public const EVENT_TYPES = ['VIEW', 'TAP', 'HIDE'];

    /** Events older than this (a phone offline for days) are dropped. */
    public const MAX_EVENT_AGE_HOURS = 48;

    public function allowedPlacements(User $user): array
    {
        return $user->notify_promos ? array_keys(AdCampaign::PLACEMENTS) : self::PROMOS_OFF_PLACEMENTS;
    }

    /** @return array{toda_id: ?string, town: ?string} */
    public function areaAt(?float $lat, ?float $lng): array
    {
        if ($lat === null || $lng === null) {
            return ['toda_id' => null, 'town' => null];
        }
        $row = rescue(fn () => DB::selectOne(
            "SELECT id, lgu_municipality FROM todas
             WHERE is_delete = 0 AND ST_Contains(boundary_polygon, ST_GeomFromText(?, 4326, 'axis-order=long-lat'))
             LIMIT 1",
            [sprintf('POINT(%F %F)', $lng, $lat)],
        ), null, report: false);

        return ['toda_id' => $row?->id, 'town' => $row?->lgu_municipality];
    }

    /** @return array{0: ?AdCampaign, 1: array{toda_id: ?string, town: ?string}} */
    public function pick(User $user, string $placement, ?float $lat = null, ?float $lng = null): array
    {
        $area = $this->areaAt($lat, $lng);
        if (! in_array($placement, $this->allowedPlacements($user), true)) {
            return [null, $area];
        }

        $now = now();
        $time = $now->format('H:i:s');
        $candidates = AdCampaign::live()
            ->whereJsonContains('placements', $placement)
            ->whereNotNull('image_path')
            ->whereHas('advertiser', fn ($q) => $q->where('is_active', true))
            ->where(fn ($q) => $q->whereNull('daily_start_time')->orWhere(fn ($q) => $q->where('daily_start_time', '<=', $time)->where('daily_end_time', '>', $time)))
            ->with('advertiser:id,business_name')
            ->get()
            ->filter(fn (AdCampaign $c) => $this->targets($c, $area));

        if ($candidates->isEmpty()) {
            return [null, $area];
        }

        $today = $this->todayCounts($user, $candidates->modelKeys(), $now);
        $pick = $candidates
            ->reject(fn (AdCampaign $c) => ($today[$c->id]['HIDE'] ?? 0) > 0 || ($today[$c->id]['VIEW'] ?? 0) >= $c->daily_cap)
            ->shuffle()
            ->sortBy([fn ($a, $b) => $b->priority <=> $a->priority, fn ($a, $b) => ($today[$a->id]['VIEW'] ?? 0) <=> ($today[$b->id]['VIEW'] ?? 0)])
            ->first();

        return [$pick, $area];
    }

    /** Store a batch from the app. Returns how many were new (repeats and bad ones are skipped). */
    public function record(User $user, array $events): int
    {
        $ids = collect($events)->pluck('campaign_id')->unique()->values();
        $campaigns = AdCampaign::whereIn('id', $ids)->get(['id', 'placements'])->keyBy('id');
        $oldest = now()->subHours(self::MAX_EVENT_AGE_HOURS);
        $latest = now()->addMinutes(5);
        $todas = DB::table('todas')->whereIn('id', collect($events)->pluck('toda_id')->filter()->unique())->pluck('lgu_municipality', 'id');

        $rows = collect($events)->map(function (array $e) use ($user, $campaigns, $oldest, $latest, $todas) {
            $campaign = $campaigns[$e['campaign_id']] ?? null;
            $at = rescue(fn () => Carbon::parse($e['occurred_at']), null, report: false);
            if (! $campaign || ! $at || $at->lt($oldest) || $at->gt($latest) || ! in_array($e['placement'], $campaign->placements ?? [], true)) {
                return null;
            }
            $todaId = isset($todas[$e['toda_id'] ?? '']) ? $e['toda_id'] : null;

            return [
                'ad_campaign_id' => $campaign->id, 'user_id' => $user->id, 'type' => $e['type'], 'placement' => $e['placement'],
                'toda_id' => $todaId, 'town' => $todaId ? $todas[$todaId] : null,
                'client_event_id' => $e['id'], 'occurred_at' => $at->min(now()), 'created_at' => now(),
            ];
        })->filter()->values();

        if ($rows->isEmpty()) {
            return 0;
        }
        $saved = DB::table('ad_events')->insertOrIgnore($rows->all());
        // Fraud guard: repeated taps, redraws and views past the daily cap are kept but not counted.
        app(AdAnalyticsService::class)->markUncounted([$user->id], $oldest);

        return $saved;
    }

    /** What the app shows. The image and link come from the portal; the ids go back with events. */
    public function toApi(AdCampaign $c, string $placement, array $area): array
    {
        return [
            'id' => $c->id,
            'placement' => $placement,
            'sponsor' => $c->advertiser?->business_name,
            'title' => $c->title,
            'body' => $c->body,
            // Relative: the app adds the server it talks to (APP_URL may not be reachable from a phone in development).
            'image_path' => route('ads.image', ['campaign' => $c->id, 'v' => $c->updated_at?->timestamp], false),
            'cta_label' => $c->ctaLabel(),
            'cta_url' => $c->ctaTarget(),
            'toda_id' => $area['toda_id'],
        ];
    }

    private function targets(AdCampaign $c, array $area): bool
    {
        if (! $c->toda_ids && ! $c->towns) {
            return true;
        }

        return ($area['toda_id'] && in_array($area['toda_id'], $c->toda_ids ?? [], true))
            || ($area['town'] && in_array($area['town'], $c->towns ?? [], true));
    }

    /** @return array<string, array<string, int>> views and hides today, per campaign */
    private function todayCounts(User $user, array $campaignIds, Carbon $now): array
    {
        return DB::table('ad_events')->where('user_id', $user->id)->whereIn('ad_campaign_id', $campaignIds)
            ->whereIn('type', ['VIEW', 'HIDE'])->where('occurred_at', '>=', $now->copy()->startOfDay())
            ->selectRaw('ad_campaign_id, type, COUNT(*) AS total')->groupBy('ad_campaign_id', 'type')->get()
            ->groupBy('ad_campaign_id')
            ->map(fn (Collection $rows) => $rows->pluck('total', 'type')->map(fn ($v) => (int) $v)->all())
            ->all();
    }
}
