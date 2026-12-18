<?php

namespace App\Services;

use App\Models\FareOrdinance;
use App\Models\FareRule;
use App\Models\PeakHourSchedule;
use App\Models\Toda;
use Illuminate\Support\Collection;

/**
 * Phase 25: the town's fare ordinance as a ceiling. A TODA fare is "above the ordinance" when it
 * charges more at any point: a higher flag-down, per-km or night fee, a shorter distance covered
 * by the flag-down, or a peak multiplier above what the ordinance allows. New fare requests above
 * it are refused; fares already above it are flagged for the town and the admins.
 *
 * Phase 36.2 decision (2026-12-18): keep refusing. A request above the ceiling is never cut down
 * on its own; the TODA is told every part that goes over and sends a corrected one.
 */
class FareOrdinanceService
{
    public const TYPES = ['IRIDE', 'WERIDE'];

    /** The ordinance in effect today for a town and trip type (the newest one already effective). */
    public function current(string $town, string $type): ?FareOrdinance
    {
        return FareOrdinance::where('lgu_municipality', $town)->where('trip_type', $type)
            ->whereDate('effective_from', '<=', today())
            ->orderByDesc('effective_from')->orderByDesc('created_at')->first();
    }

    /** @return array<string, ?FareOrdinance> keyed by trip type */
    public function currentForTown(string $town): array
    {
        return collect(self::TYPES)->mapWithKeys(fn ($t) => [$t => $this->current($town, $t)])->all();
    }

    /**
     * Where a fare goes above the ordinance, in plain words; empty when it doesn't (or no
     * ordinance is recorded for the town).
     *
     * @param  array{base_fare: float, base_distance_meters: int, per_km_rate: float, night_differential_fee: float}  $rule
     * @return list<string>
     */
    public function problems(?FareOrdinance $ord, array $rule): array
    {
        if (! $ord) {
            return [];
        }
        $peso = fn ($v) => '₱'.number_format((float) $v, 2);
        $out = [];
        if ((float) $rule['base_fare'] > (float) $ord->base_fare) {
            $out[] = "flag-down {$peso($rule['base_fare'])} is above the ordinance's {$peso($ord->base_fare)}";
        }
        if ((int) $rule['base_distance_meters'] < $ord->base_distance_meters) {
            $out[] = 'the flag-down covers '.number_format($rule['base_distance_meters'] / 1000, 1).' km, less than the ordinance\'s '.number_format($ord->base_distance_meters / 1000, 1).' km';
        }
        if ((float) $rule['per_km_rate'] > (float) $ord->per_km_rate) {
            $out[] = "per km {$peso($rule['per_km_rate'])} is above the ordinance's {$peso($ord->per_km_rate)}";
        }
        if ((float) $rule['night_differential_fee'] > (float) $ord->night_differential_fee) {
            $out[] = "night fee {$peso($rule['night_differential_fee'])} is above the ordinance's {$peso($ord->night_differential_fee)}";
        }

        return $out;
    }

    /** The highest peak multiplier the town allows (the lower of the two trip types), or null with no ordinance. */
    public function maxPeak(string $town): ?float
    {
        $caps = collect($this->currentForTown($town))->filter()->map(fn (FareOrdinance $o) => (float) $o->max_peak_multiplier);

        return $caps->isEmpty() ? null : $caps->min();
    }

    /**
     * Problems with a proposed change to a TODA's fares, for the fare request and its approval.
     *
     * @param  array<string, array>  $rules  per trip type
     * @return list<string>
     */
    public function problemsForRules(Toda $toda, array $rules): array
    {
        $out = [];
        foreach ($rules as $type => $rule) {
            if (! ($rule['is_active'] ?? true)) {
                continue;
            }
            foreach ($this->problems($this->current($toda->lgu_municipality, $type), $rule) as $p) {
                $out[] = ($type === 'IRIDE' ? 'iRide' : 'weRide').': '.$p;
            }
        }

        return $out;
    }

    public function peakProblem(Toda $toda, float $multiplier): ?string
    {
        $cap = $this->maxPeak($toda->lgu_municipality);
        if ($cap === null || $multiplier <= $cap) {
            return null;
        }

        return $cap <= 1.0
            ? "The {$toda->lgu_municipality} fare ordinance does not allow peak pricing."
            : "The {$toda->lgu_municipality} fare ordinance allows peak pricing up to {$cap}x only.";
    }

    /**
     * Every TODA of a town against the ordinance: current fares, peak windows and what is above it.
     *
     * @return Collection<int, array>
     */
    public function matrix(string $town): Collection
    {
        $ords = $this->currentForTown($town);
        $cap = $this->maxPeak($town);

        return Toda::where('lgu_municipality', $town)->orderBy('code')->get()->map(function (Toda $toda) use ($ords, $cap) {
            $rules = FareRule::where('toda_id', $toda->id)->where('is_active', true)->get()->keyBy('trip_type');
            $peaks = PeakHourSchedule::where('toda_id', $toda->id)->where('is_active', true)->get();
            $rows = collect(self::TYPES)->mapWithKeys(fn ($t) => [$t => $rules[$t] ?? null]);
            $problems = $rows->map(fn ($r, $t) => $r ? $this->problems($ords[$t], $r->only(['base_fare', 'base_distance_meters', 'per_km_rate', 'night_differential_fee'])) : [])->all();
            $peakAbove = $cap === null ? collect() : $peaks->filter(fn ($p) => (float) $p->multiplier > $cap)->values();

            return [
                'toda' => $toda,
                'rules' => $rows->all(),
                'problems' => $problems,
                'peaks' => $peaks,
                'peak_above' => $peakAbove,
                'compliant' => collect($problems)->flatten()->isEmpty() && $peakAbove->isEmpty(),
            ];
        });
    }
}
