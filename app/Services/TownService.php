<?php

namespace App\Services;

use App\Models\AdCampaign;
use App\Models\FareOrdinance;
use App\Models\Toda;
use App\Models\Town;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 28: running several towns on one system. Starts a new town from an existing one,
 * renames a town everywhere it is named, and compares towns side by side.
 */
class TownService
{
    /** Tables that name a town by text, and the column. Renaming a town updates them all. */
    private const NAMED_IN = [
        ['todas', 'lgu_municipality'],
        ['toda_applications', 'lgu_municipality'],
        ['fare_ordinances', 'lgu_municipality'],
        ['road_restrictions', 'lgu_municipality'],
        ['users', 'lgu_municipality'],
        ['ad_events', 'town'],
        ['ad_daily_stats', 'town'],
    ];

    public function __construct(
        private ActivityLoggerService $logger,
        private LguReportService $reports,
        private FareOrdinanceService $ordinances,
    ) {}

    /**
     * Adds a town. Copying from another town brings its own settings and its fare ordinances in
     * effect (as a starting point, marked as copied), and can add the new town to the other
     * town's town-wide ads. Nothing that belongs to a place (TODAs, terminals, roads) is copied.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: Town, 1: array{ordinances: int, ads: int}}
     */
    public function create(array $attributes, ?Town $from, bool $copyAds, User $by): array
    {
        return DB::transaction(function () use ($attributes, $from, $copyAds, $by) {
            $town = Town::create($attributes + [
                'copied_from_id' => $from?->id,
                'settings' => $from && ! array_key_exists('settings', $attributes) ? $from->settings : ($attributes['settings'] ?? null),
            ]);
            $copied = ['ordinances' => 0, 'ads' => 0];

            if ($from) {
                foreach ($this->ordinances->currentForTown($from->name) as $ordinance) {
                    if (! $ordinance) {
                        continue;
                    }
                    FareOrdinance::create([
                        ...$ordinance->only(['ordinance_number', 'trip_type', 'base_fare', 'base_distance_meters', 'per_km_rate', 'night_differential_fee', 'max_peak_multiplier']),
                        'lgu_municipality' => $town->name,
                        'effective_from' => today(),
                        'notes' => "Copied from {$from->name}. Replace it with {$town->name}'s own ordinance.",
                        'created_by' => $by->id,
                    ]);
                    $copied['ordinances']++;
                }

                if ($copyAds) {
                    AdCampaign::whereJsonContains('towns', $from->name)->whereIn('status', ['DRAFT', 'PENDING', 'APPROVED'])->get()
                        ->each(function (AdCampaign $ad) use ($town, &$copied) {
                            $ad->update(['towns' => array_values(array_unique([...$ad->towns, $town->name]))]);
                            $copied['ads']++;
                        });
                }
            }

            $this->logger->log('town_created', $town, null, ['name' => $town->name, 'status' => $town->status, 'copied_from' => $from?->name] + $copied);

            return [$town, $copied];
        });
    }

    /** Renames a town in every table that names it, and in ads aimed at it. */
    public function rename(Town $town, string $name): void
    {
        $old = $town->name;
        if ($old === $name) {
            return;
        }

        DB::transaction(function () use ($town, $old, $name) {
            $town->update(['name' => $name]);
            foreach (self::NAMED_IN as [$table, $column]) {
                DB::table($table)->where($column, $old)->update([$column => $name]);
            }
            AdCampaign::withTrashedRecords()->whereJsonContains('towns', $old)->get()->each(
                fn (AdCampaign $ad) => $ad->update(['towns' => array_values(array_unique(array_map(fn ($t) => $t === $old ? $name : $t, $ad->towns)))])
            );
            $this->logger->log('town_renamed', $town, ['name' => $old], ['name' => $name]);
        });
    }

    /**
     * Towns side by side for this month: size, rides and money, service and compliance.
     *
     * @param  Collection<int, Town>  $towns
     * @return Collection<int, array<string, mixed>>
     */
    public function compare(Collection $towns): Collection
    {
        $from = now()->startOfMonth();

        return $towns->map(function (Town $town) use ($from) {
            $kpis = $this->reports->overview($town->name)['kpis'];
            $ids = Toda::where('lgu_municipality', $town->name)->pluck('id');

            $money = DB::table('commission_records as c')->join('trips as t', 't.id', '=', 'c.trip_id')
                ->whereIn('t.toda_id', $ids)->where('c.is_delete', false)->where('c.created_at', '>=', $from)
                ->selectRaw('COALESCE(SUM(c.gross_fare), 0) AS gross, COALESCE(SUM(c.commission_amount), 0) AS commission')->first();
            $rating = DB::table('ratings_feedback as r')
                ->join('driver_toda_memberships as m', fn ($j) => $j->on('m.driver_id', '=', 'r.driver_id')->where('m.is_active', true)->where('m.is_delete', false))
                ->whereIn('m.toda_id', $ids)->where('r.is_delete', false)->where('r.created_at', '>=', $from)->avg('r.rating');
            $terminals = DB::table('terminals')->whereIn('toda_id', $ids)->where('is_active', true)->where('is_delete', false)->count();

            return [
                'town' => $town,
                'todas' => $kpis['todas'],
                'terminals' => $terminals,
                'drivers' => $kpis['drivers'],
                'rides' => $kpis['rides'],
                'gross' => round((float) $money->gross, 2),
                'commission' => round((float) $money->commission, 2),
                'rating' => $rating !== null ? round((float) $rating, 2) : null,
                'open_complaints' => $kpis['open_complaints'],
                'sos' => $kpis['sos'],
                'papers_expired' => $kpis['papers_expired'],
                'fares_above' => $kpis['fares_above'],
                'has_ordinance' => collect($this->ordinances->currentForTown($town->name))->filter()->isNotEmpty(),
                'commission_rate' => SettlementService::commissionRate($town->name),
            ];
        });
    }
}
