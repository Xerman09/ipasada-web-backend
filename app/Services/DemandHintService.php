<?php

namespace App\Services;

use App\Models\DriverTodaMembership;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Phase 36.5: "Busy near the market now" for the rider app. From the same numbers as the demand
 * report (bookings by hour and by pickup spot, grouped to about 100 m): the spot in the driver's
 * TODA where most rides started at this weekday and hour over the last few weeks. Shown only when
 * the spot is really busy then, so the card means something when it appears.
 */
class DemandHintService
{
    /** Weeks of the same weekday and hour to look back on. */
    public const WEEKS = 6;

    /** Bookings per hour (on average over those weeks) for a spot to count as busy. */
    public const MIN_PER_HOUR = 1.5;

    /** @return array{label: string, latitude: float, longitude: float, usual_per_hour: float, hour: int}|null */
    public function forDriver(User $driver, ?CarbonInterface $at = null): ?array
    {
        $todaId = DriverTodaMembership::where('driver_id', $driver->id)->where('is_active', true)->latest('approved_at')->value('toda_id');

        return $todaId ? $this->forToda($todaId, $at) : null;
    }

    /** @return array{label: string, latitude: float, longitude: float, usual_per_hour: float, hour: int}|null */
    public function forToda(string $todaId, ?CarbonInterface $at = null): ?array
    {
        $at ??= now();
        $key = "demand-hint:{$todaId}:".$at->format('Y-m-d-H');

        return Cache::remember($key, 600, function () use ($todaId, $at) {
            // Times are stored in the app's time zone, so WEEKDAY() and HOUR() are local. WEEKDAY(): 0 = Monday.
            $spot = DB::table('bookings')
                ->where('toda_id', $todaId)->where('is_delete', 0)
                ->where('created_at', '>=', $at->copy()->subWeeks(self::WEEKS)->startOfDay())
                ->where('created_at', '<', $at->copy()->startOfDay())
                ->whereRaw('WEEKDAY(created_at) + 1 = ?', [$at->dayOfWeekIso])
                ->whereRaw('HOUR(created_at) = ?', [$at->hour])
                ->selectRaw('ROUND(ST_Latitude(pickup_location), 3) AS lat, ROUND(ST_Longitude(pickup_location), 3) AS lng, COUNT(*) AS total, MAX(pickup_address) AS address, MAX(origin_barangay) AS barangay')
                ->groupBy('lat', 'lng')
                ->orderByDesc('total')
                ->first();
            if (! $spot) {
                return null;
            }
            $perHour = (int) $spot->total / self::WEEKS;
            if ($perHour < self::MIN_PER_HOUR) {
                return null;
            }

            return [
                'label' => $spot->address ?: ($spot->barangay ?: sprintf('%.3f, %.3f', $spot->lat, $spot->lng)),
                'latitude' => (float) $spot->lat,
                'longitude' => (float) $spot->lng,
                'usual_per_hour' => round($perHour, 1),
                'hour' => $at->hour,
            ];
        });
    }
}
