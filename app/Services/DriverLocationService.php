<?php

namespace App\Services;

use App\Events\DriverLocationUpdated;
use App\Exceptions\LocationRejectedException;
use App\Models\Trip;
use App\Models\TripLocationTrack;
use App\Models\User;
use App\Support\SafeBroadcast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * High-frequency GPS ingestion (Task 7.1).
 *
 * Every accepted fix updates the Redis GEO index drivers:online and the per-driver key
 * driver:location:{id} (read by the queue watchdog and shared-ride matching). During a
 * trip the fix is broadcast to the passenger's map, and at most one row per 15 seconds
 * per trip is written to trip_location_tracks.
 */
class DriverLocationService
{
    public const GEO_KEY = 'drivers:online';

    /** Last-seen time per driver in drivers:online, used to drop drivers who went silent. */
    public const SEEN_KEY = 'drivers:online:seen';

    public const MAX_SPEED_KMH = 100;

    /** Minimum gap between stored track points for one trip. */
    public const TRACK_INTERVAL_SECONDS = 15;

    /** Drivers silent this long are removed from drivers:online. */
    public const OFFLINE_AFTER_SECONDS = 600;

    public const ACTIVE_TRIP_STATUSES = ['ASSIGNED', 'DRIVER_ARRIVED', 'IN_PROGRESS'];

    public function __construct(
        private readonly FareCalculatorService $geo,
        private readonly ActivityLoggerService $logger,
    ) {}

    /**
     * @return array{trip_id: ?string, stored: bool, calculated_speed_kmh: ?float}
     *
     * @throws LocationRejectedException
     */
    public function ingest(User $driver, Point $location, ?float $speedKmh, ?float $heading, bool $isMockGps): array
    {
        if ($isMockGps) {
            $this->logger->log('location_mock_gps_blocked', $driver, null, ['lat' => $location->latitude, 'lng' => $location->longitude]);
            throw new LocationRejectedException('MOCK_GPS', 'Turn off mock location apps. This was recorded.');
        }
        if ($speedKmh !== null && $speedKmh > self::MAX_SPEED_KMH) {
            throw new LocationRejectedException('IMPOSSIBLE_SPEED', sprintf('A reported speed of %d km/h is not possible for a tricycle.', (int) round($speedKmh)));
        }

        // Speed worked out from the previous fix catches spoofed jumps the phone does not report.
        $now = now();
        $calculated = $this->speedSinceLastFix($driver, $location, $now);
        if ($calculated !== null && $calculated > self::MAX_SPEED_KMH) {
            $this->logger->log('location_impossible_jump_blocked', $driver, null, ['calculated_speed_kmh' => round($calculated, 1)]);
            throw new LocationRejectedException('IMPOSSIBLE_SPEED', sprintf('This location is too far from your last one (about %d km/h). Check your GPS.', (int) round($calculated)));
        }

        $this->remember($driver, $location, $now);
        app(DriverActivityTracker::class)->touch($driver->id, $now);

        $trip = Trip::where('driver_id', $driver->id)->whereIn('status', self::ACTIVE_TRIP_STATUSES)->latest()->first();
        $stored = false;
        if ($trip) {
            SafeBroadcast::send(new DriverLocationUpdated($trip->id, $location->latitude, $location->longitude, $speedKmh, $heading, $now->toIso8601String()));

            // SET NX with a 15-second expiry: only the first fix in each window is written.
            if (Redis::set("trip:track:last:{$trip->id}", $now->timestamp, 'EX', self::TRACK_INTERVAL_SECONDS, 'NX')) {
                TripLocationTrack::create([
                    'trip_id' => $trip->id,
                    'driver_id' => $driver->id,
                    'location' => $location,
                    'speed_kmh' => $speedKmh ?? ($calculated !== null ? round($calculated, 2) : null),
                    'heading' => $heading,
                    'recorded_at' => $now,
                ]);
                $stored = true;
            }
        }

        return ['trip_id' => $trip?->id, 'stored' => $stored, 'calculated_speed_kmh' => $calculated === null ? null : round($calculated, 1)];
    }

    /** Removes drivers who have not sent a fix for OFFLINE_AFTER_SECONDS from drivers:online. */
    public function pruneOffline(): int
    {
        $cutoff = now()->subSeconds(self::OFFLINE_AFTER_SECONDS)->timestamp;
        $stale = (array) Redis::zrangebyscore(self::SEEN_KEY, '-inf', (string) $cutoff);
        if ($stale !== []) {
            Redis::zrem(self::GEO_KEY, ...$stale);
            Redis::zrem(self::SEEN_KEY, ...$stale);
        }

        return count($stale);
    }

    private function remember(User $driver, Point $location, Carbon $at): void
    {
        Redis::geoadd(self::GEO_KEY, $location->longitude, $location->latitude, $driver->id);
        Redis::zadd(self::SEEN_KEY, $at->timestamp, $driver->id);
        Redis::setex(sprintf(TerminalQueueService::LOCATION_KEY, $driver->id), TerminalQueueService::LOCATION_TTL_SECONDS, json_encode([
            'lat' => $location->latitude, 'lng' => $location->longitude, 'at' => $at->toIso8601String(),
            // Millisecond time for the speed check: whole seconds would skew a 3-second gap by up to a third.
            'ts' => $at->getPreciseTimestamp(3) / 1000,
        ]));
    }

    /** km/h implied by the distance from the last fix, or null when there is no recent fix to compare. */
    private function speedSinceLastFix(User $driver, Point $location, Carbon $now): ?float
    {
        $last = json_decode((string) Redis::get(sprintf(TerminalQueueService::LOCATION_KEY, $driver->id)), true);
        if (! isset($last['lat'], $last['lng'], $last['at'])) {
            return null;
        }

        $seconds = isset($last['ts'])
            ? abs($now->getPreciseTimestamp(3) / 1000 - (float) $last['ts'])
            : Carbon::parse($last['at'])->diffInSeconds($now, true);
        if ($seconds < 2 || $seconds > 300) {
            return null;   // too close together to be reliable, or too old to compare
        }

        $meters = $this->geo->distanceMeters(new Point((float) $last['lat'], (float) $last['lng'], 4326), $location);

        return $meters / $seconds * 3.6;
    }
}
