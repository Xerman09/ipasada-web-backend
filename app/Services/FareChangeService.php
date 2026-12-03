<?php

namespace App\Services;

use App\Models\FareChangeRequest;
use App\Models\FareRule;
use App\Models\PeakHourSchedule;
use App\Models\Toda;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Fare changes go through an admin: a TODA president proposes new fare rules or a new peak-hour
 * window, an admin approves (it takes effect then) or rejects it with a reason. A TODA has at most
 * one pending fare-rule change; proposing again replaces it. Removing a peak window lowers fares,
 * so it stays immediate.
 */
class FareChangeService
{
    public const FIELDS = ['base_fare', 'base_distance_meters', 'per_km_rate', 'night_differential_fee', 'is_active'];

    public function __construct(private ActivityLoggerService $logger) {}

    /** Current fare rules of a TODA, as stored values (null for a trip type never set up). */
    public function currentRules(string $todaId): array
    {
        return collect(['IRIDE', 'WERIDE'])->mapWithKeys(function ($type) use ($todaId) {
            $rule = FareRule::where('toda_id', $todaId)->where('trip_type', $type)->first();

            return [$type => $rule ? self::normalize($rule->only(self::FIELDS)) : null];
        })->all();
    }

    /** @param  array<string, array>  $rules  per trip type: the five fields */
    public function proposeRules(User $president, array $rules, ?string $note): ?FareChangeRequest
    {
        $current = $this->currentRules($president->toda_id);
        $proposed = collect($rules)->map(fn ($r) => self::normalize($r))->filter(fn ($r, $type) => $r !== ($current[$type] ?? null))->all();
        if (! $proposed) {
            return null;
        }
        $this->assertWithinOrdinance(Toda::findOrFail($president->toda_id), $proposed);

        return DB::transaction(function () use ($president, $proposed, $current, $note) {
            FareChangeRequest::where('toda_id', $president->toda_id)->where('kind', 'FARE_RULES')->where('status', 'PENDING')
                ->update(['status' => 'WITHDRAWN', 'reviewed_at' => now(), 'review_note' => 'Replaced by a newer request.']);

            $request = FareChangeRequest::create([
                'toda_id' => $president->toda_id, 'kind' => 'FARE_RULES', 'proposed' => $proposed,
                'previous' => array_intersect_key($current, $proposed), 'note' => $note, 'requested_by' => $president->id,
            ]);
            $this->logger->log('fare_change_requested', $request, $request->previous, $proposed);

            return $request;
        });
    }

    public function proposePeak(User $president, array $window, ?string $note): FareChangeRequest
    {
        $this->assertWithinOrdinance(Toda::findOrFail($president->toda_id), null, (float) $window['multiplier']);
        $request = FareChangeRequest::create([
            'toda_id' => $president->toda_id, 'kind' => 'PEAK_WINDOW', 'proposed' => $window, 'note' => $note, 'requested_by' => $president->id,
        ]);
        $this->logger->log('fare_change_requested', $request, null, $window);

        return $request;
    }

    public function approve(FareChangeRequest $request, User $admin, ?string $note): void
    {
        DB::transaction(function () use ($request, $admin, $note) {
            $request = FareChangeRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($request->status !== 'PENDING') {
                throw new \DomainException('This request was already decided.');
            }
            // Phase 25: the ordinance may have changed since the TODA asked.
            $toda = Toda::findOrFail($request->toda_id);
            $request->kind === 'FARE_RULES'
                ? $this->assertWithinOrdinance($toda, $request->proposed)
                : $this->assertWithinOrdinance($toda, null, (float) $request->proposed['multiplier']);

            if ($request->kind === 'FARE_RULES') {
                foreach ($request->proposed as $type => $values) {
                    $rule = FareRule::firstOrNew(['toda_id' => $request->toda_id, 'trip_type' => $type]);
                    $old = $rule->exists ? $rule->only(self::FIELDS) : null;
                    $rule->fill($values)->save();
                    $this->logger->log('fare_rule_updated', $rule, $old, $rule->only(self::FIELDS));
                }
            } else {
                $peak = PeakHourSchedule::create([...$request->proposed, 'toda_id' => $request->toda_id, 'is_active' => true]);
                $this->logger->log('peak_hour_created', $peak, null, $request->proposed);
            }

            $request->update(['status' => 'APPROVED', 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'review_note' => $note]);
            $this->logger->log('fare_change_approved', $request, null, ['note' => $note]);
        });
    }

    public function reject(FareChangeRequest $request, User $admin, string $note): void
    {
        if ($request->status !== 'PENDING') {
            throw new \DomainException('This request was already decided.');
        }
        $request->update(['status' => 'REJECTED', 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'review_note' => $note]);
        $this->logger->log('fare_change_rejected', $request, null, ['note' => $note]);
    }

    public function withdraw(FareChangeRequest $request): void
    {
        if ($request->status !== 'PENDING') {
            throw new \DomainException('This request was already decided.');
        }
        $request->update(['status' => 'WITHDRAWN', 'reviewed_at' => now(), 'review_note' => 'Withdrawn by the TODA.']);
        $this->logger->log('fare_change_withdrawn', $request);
    }

    /** Phase 25: fares may not go above the town's fare ordinance. */
    private function assertWithinOrdinance(Toda $toda, ?array $rules, ?float $peak = null): void
    {
        $ordinance = app(FareOrdinanceService::class);
        $problems = $rules ? $ordinance->problemsForRules($toda, $rules) : [];
        if ($peak !== null && ($p = $ordinance->peakProblem($toda, $peak))) {
            $problems[] = $p;
        }
        if ($problems) {
            throw new \DomainException('Above the '.$toda->lgu_municipality.' fare ordinance: '.implode('; ', $problems).'.');
        }
    }

    /** Same shape and types whether it came from a form or the database, so changes compare cleanly. */
    public static function normalize(array $r): array
    {
        return [
            'base_fare' => round((float) $r['base_fare'], 2),
            'base_distance_meters' => (int) $r['base_distance_meters'],
            'per_km_rate' => round((float) $r['per_km_rate'], 2),
            'night_differential_fee' => round((float) $r['night_differential_fee'], 2),
            'is_active' => filter_var($r['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
