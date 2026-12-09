<?php

namespace App\Jobs;

use App\Events\TripSafetyAlert;
use App\Models\Booking;
use App\Models\Trip;
use App\Models\TripLocationTrack;
use App\Services\ActivityLoggerService;
use App\Services\TerminalQueueService;
use App\Services\TripSafetyService;
use App\Support\SafeBroadcast;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Route deviation and stop watchdog (Task 7.2), scheduled every minute.
 *
 * For each IN_PROGRESS trip it warns the command center when the driver is more than
 * 500 m from the straight pickup-to-dropoff line of every passenger on board (MySQL
 * ST_Distance), or has stood still for over 7 minutes away from a terminal or a pickup
 * or drop-off point. Each kind of alert is sent at most once per 10 minutes per trip.
 */
class DetectRouteDeviationJob
{
    use Dispatchable;

    public const MAX_OFFSET_METERS = 500;

    public const STATIONARY_SECONDS = 420;

    /** Moving less than this counts as standing still. */
    public const STATIONARY_RADIUS_METERS = 30;

    /** Within this of a pickup, drop-off or terminal is a designated stop. */
    public const STOP_RADIUS_METERS = 60;

    public const ALERT_COOLDOWN_SECONDS = 600;

    /** A live fix older than this is not used. */
    public const FRESH_FIX_SECONDS = 120;

    /** @return array{checked: int, deviation: int, stationary: int} */
    public function handle(ActivityLoggerService $logger, TripSafetyService $safety): array
    {
        $summary = ['checked' => 0, 'deviation' => 0, 'stationary' => 0];
        // Phase 19: ride checks nobody answered in time go to the command center.
        $safety->expireRideChecks();

        Trip::where('status', 'IN_PROGRESS')->with('terminal')->get()->each(function (Trip $trip) use ($logger, $safety, &$summary) {
            $here = $this->currentLocation($trip);
            if (! $here) {
                return;
            }
            $summary['checked']++;
            $riding = Booking::where('trip_id', $trip->id)->where('status', 'BOARDED')->get();

            if ($riding->isNotEmpty()) {
                $offset = $this->offsetFromRoutes($here, $riding);
                if ($offset > self::MAX_OFFSET_METERS
                    && $this->alert($trip, TripSafetyAlert::ROUTE_DEVIATION, sprintf('Driver is %d m off the expected route.', (int) round($offset)), $here, $logger, ['offset_meters' => round($offset, 1)])) {
                    $summary['deviation']++;
                    $safety->openRideCheck($trip, 'ROUTE_DEVIATION', $here);
                }
            }

            if ($this->isStationaryAwayFromStops($trip, $here)
                && $this->alert($trip, TripSafetyAlert::STATIONARY, 'Tricycle has not moved for over 7 minutes away from any stop.', $here, $logger)) {
                $summary['stationary']++;
                $safety->openRideCheck($trip, 'STATIONARY', $here);
            }
        });

        return $summary;
    }

    /** The driver's live fix if fresh, otherwise the newest stored track point. */
    private function currentLocation(Trip $trip): ?Point
    {
        $ping = json_decode((string) rescue(fn () => Redis::get(sprintf(TerminalQueueService::LOCATION_KEY, $trip->driver_id)), null, false), true);
        if (isset($ping['lat'], $ping['lng'], $ping['at']) && Carbon::parse($ping['at'])->gte(now()->subSeconds(self::FRESH_FIX_SECONDS))) {
            return new Point((float) $ping['lat'], (float) $ping['lng'], 4326);
        }

        $track = TripLocationTrack::where('trip_id', $trip->id)->where('recorded_at', '>=', now()->subSeconds(self::FRESH_FIX_SECONDS))->latest('recorded_at')->first();

        return $track?->location;
    }

    /** Smallest distance from the driver to any riding passenger's straight pickup-to-dropoff line. */
    private function offsetFromRoutes(Point $here, Collection $riding): float
    {
        return $riding->map(function (Booking $b) use ($here) {
            $line = sprintf('LINESTRING(%F %F, %F %F)', $b->pickup_location->longitude, $b->pickup_location->latitude, $b->dropoff_location->longitude, $b->dropoff_location->latitude);

            return (float) DB::selectOne(
                "SELECT ST_Distance(ST_GeomFromText(?, 4326, 'axis-order=long-lat'), ST_GeomFromText(?, 4326, 'axis-order=long-lat')) AS meters",
                [sprintf('POINT(%F %F)', $here->longitude, $here->latitude), $line],
            )->meters;
        })->min();
    }

    /**
     * Standing still: stored track points cover the last 7 minutes and all lie within 30 m
     * of the current position, which is not at a terminal or one of the trip's stops.
     */
    private function isStationaryAwayFromStops(Trip $trip, Point $here): bool
    {
        $since = now()->subSeconds(self::STATIONARY_SECONDS);
        $points = TripLocationTrack::where('trip_id', $trip->id)->where('recorded_at', '>=', $since->copy()->subSeconds(30))->orderBy('recorded_at')->get();

        // Need a point from (about) 7 minutes ago, or we cannot tell how long it has stood.
        if ($points->isEmpty() || $points->first()->recorded_at->gt($since->copy()->addSeconds(20))) {
            return false;
        }
        if ($points->contains(fn (TripLocationTrack $t) => $this->meters($t->location, $here) > self::STATIONARY_RADIUS_METERS)) {
            return false;
        }

        $stops = Booking::where('trip_id', $trip->id)->get()
            ->flatMap(fn (Booking $b) => [$b->pickup_location, $b->dropoff_location])
            ->push($trip->terminal?->location)->filter();

        return ! $stops->contains(fn (Point $stop) => $this->meters($stop, $here) <= self::STOP_RADIUS_METERS);
    }

    /** @return bool false when the same alert was already sent within the cooldown */
    private function alert(Trip $trip, string $type, string $message, Point $here, ActivityLoggerService $logger, array $extra = []): bool
    {
        if (! Redis::set("trip:alert:{$type}:{$trip->id}", '1', 'EX', self::ALERT_COOLDOWN_SECONDS, 'NX')) {
            return false;
        }

        SafeBroadcast::send(new TripSafetyAlert($trip, $type, $message, $here->latitude, $here->longitude));
        $logger->log($type === TripSafetyAlert::ROUTE_DEVIATION ? 'trip_route_deviation' : 'trip_stationary_alert', $trip, null,
            ['lat' => $here->latitude, 'lng' => $here->longitude, ...$extra]);

        return true;
    }

    private function meters(Point $a, Point $b): float
    {
        return (float) DB::selectOne(
            'SELECT ST_Distance_Sphere(ST_SRID(Point(?, ?), 4326), ST_SRID(Point(?, ?), 4326)) AS m',
            [$a->longitude, $a->latitude, $b->longitude, $b->latitude],
        )->m;
    }
}
