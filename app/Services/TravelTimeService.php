<?php

namespace App\Services;

use App\Models\Toda;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Phase 36.4: how long a tricycle takes between two points, learned from the town's past rides.
 *
 * Each finished ride gives a speed: the straight line from pickup to drop-off over the time from
 * boarding to drop-off. That "straight-line speed" already includes the turns, traffic and stops
 * of real streets, so dividing a new straight-line distance by it gives a fair estimate without a
 * routing service. Speeds are kept per town and hour of day (the middle value, so one odd ride
 * does not skew it). An hour with too few rides uses the town's all-day speed, and a town with too
 * few rides uses DEFAULT_KMH.
 */
class TravelTimeService
{
    /** Straight-line km/h of a town tricycle, turns and stops included, before there are rides to learn from. */
    public const DEFAULT_KMH = 14.0;

    /** Rides needed before an hour (or a town) uses its own speed. */
    public const MIN_RIDES = 8;

    public const LOOKBACK_DAYS = 60;

    /** At most this many recent rides are read per town. */
    public const MAX_RIDES = 5000;

    /** Rides shorter than this, or slower or faster than these speeds, are left out as odd. */
    public const MIN_METERS = 300;

    public const MIN_KMH = 3.0;

    public const MAX_KMH = 45.0;

    /** Whole minutes (at least 1) from one point to another in this town at this time. */
    public function minutes(Point $from, Point $to, ?string $town, ?CarbonInterface $at = null): int
    {
        $kmh = $this->speedKmh($town, ($at ?? now())->hour);

        return max(1, (int) ceil(self::meters($from, $to) / 1000 / $kmh * 60));
    }

    /** The straight-line km/h to use for this town and hour of day. */
    public function speedKmh(?string $town, int $hour): float
    {
        if (! $town) {
            return self::DEFAULT_KMH;
        }
        $speeds = Cache::remember('travel-speeds:'.md5($town), 3600, fn () => $this->learn($town));

        return (float) ($speeds['hours'][$hour] ?? $speeds['all'] ?? self::DEFAULT_KMH);
    }

    /**
     * The town's speeds from its recent finished rides.
     *
     * @return array{all: ?float, hours: array<int, float>}
     */
    public function learn(string $town): array
    {
        // Times are stored in the app's time zone (Manila), so HOUR() is the local hour.
        $rides = DB::table('bookings')
            ->whereIn('toda_id', Toda::where('lgu_municipality', $town)->select('id'))
            ->where('status', 'COMPLETED')->where('is_delete', 0)
            ->whereNotNull('boarded_at')->whereNotNull('dropped_off_at')
            ->where('boarded_at', '>=', now()->subDays(self::LOOKBACK_DAYS))
            ->orderByDesc('boarded_at')->limit(self::MAX_RIDES)
            ->selectRaw('ST_Distance_Sphere(pickup_location, dropoff_location) AS meters, TIMESTAMPDIFF(SECOND, boarded_at, dropped_off_at) AS seconds, HOUR(boarded_at) AS hour')
            ->get();

        $byHour = [];
        $all = [];
        foreach ($rides as $ride) {
            $seconds = (int) $ride->seconds;
            $meters = (float) $ride->meters;
            if ($seconds <= 0 || $meters < self::MIN_METERS) {
                continue;
            }
            $kmh = $meters / 1000 / ($seconds / 3600);
            if ($kmh < self::MIN_KMH || $kmh > self::MAX_KMH) {
                continue;
            }
            $byHour[(int) $ride->hour][] = $kmh;
            $all[] = $kmh;
        }

        $hours = [];
        foreach ($byHour as $hour => $speeds) {
            if (count($speeds) >= self::MIN_RIDES) {
                $hours[$hour] = round(self::middle($speeds), 2);
            }
        }
        ksort($hours);

        return ['all' => count($all) >= self::MIN_RIDES ? round(self::middle($all), 2) : null, 'hours' => $hours];
    }

    /** Forget a town's learned speeds (for tests and after a big data change). */
    public function forget(string $town): void
    {
        Cache::forget('travel-speeds:'.md5($town));
    }

    /** @param  list<float>  $values */
    private static function middle(array $values): float
    {
        sort($values);
        $n = count($values);

        return $n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
    }

    /** Great-circle metres between two points. */
    public static function meters(Point $a, Point $b): float
    {
        $dLat = deg2rad($b->latitude - $a->latitude);
        $dLng = deg2rad($b->longitude - $a->longitude);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a->latitude)) * cos(deg2rad($b->latitude)) * sin($dLng / 2) ** 2;

        return 2 * 6371000 * asin(min(1, sqrt($h)));
    }
}
