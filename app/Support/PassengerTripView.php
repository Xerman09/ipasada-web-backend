<?php

namespace App\Support;

use App\Events\TripStatusChanged;
use App\Models\Booking;
use App\Models\Town;
use App\Models\TripLocationTrack;
use App\Services\TravelTimeService;
use Illuminate\Support\Str;

/**
 * The trip as the passenger sees it (Task 9.4): who is driving, where the tricycle is, the
 * 5-minute pickup wait, and on shared rides the order of stops. Other passengers' stops are
 * listed without their names or locations (RA 10173).
 *
 * Phase 36.4: eta is about how many minutes until the driver reaches the pickup (before boarding)
 * or the drop-off (on board), from the driver's last GPS fix and the town's past ride speeds.
 */
class PassengerTripView
{
    /** Bookings that still ride, or rode, in the tricycle. */
    private const ON_BOARD = ['ACCEPTED', 'BOARDED', 'COMPLETED'];

    public static function make(Booking $booking): ?array
    {
        $trip = $booking->trip()->with(['driver:id,full_name', 'driver.driverProfile:id,user_id,rating_avg,total_trips', 'vehicle:id,plate_number,make_model'])->first();
        if (! $trip) {
            return null;
        }

        $live = in_array($booking->status, ['ACCEPTED', 'BOARDED'], true);
        $last = $live ? TripLocationTrack::where('trip_id', $trip->id)->latest('recorded_at')->first() : null;
        $membership = $trip->driver?->todaMemberships()->where('toda_id', $trip->toda_id)->where('is_active', true)->first();
        $profile = $trip->driver?->driverProfile;

        return [
            'id' => $trip->id,
            'status' => $trip->status,
            'driver' => [
                'first_name' => $trip->driver ? Str::before($trip->driver->full_name, ' ') : null,
                'body_number' => $membership?->body_number,
                'plate_number' => $trip->vehicle?->plate_number,
                'make_model' => $trip->vehicle?->make_model,
                'rating_avg' => $profile?->rating_avg !== null ? (float) $profile->rating_avg : null,
                'total_trips' => $profile?->total_trips,
            ],
            'driver_location' => $last ? [
                'latitude' => $last->location->latitude,
                'longitude' => $last->location->longitude,
                'recorded_at' => $last->recorded_at?->toIso8601String(),
            ] : null,
            'wait' => $booking->status === 'ACCEPTED' && $booking->driver_arrived_at ? [
                'seconds' => TripStatusChanged::WAIT_SECONDS,
                'arrived_at' => $booking->driver_arrived_at->toIso8601String(),
                'ends_at' => $booking->driver_arrived_at->copy()->addSeconds(TripStatusChanged::WAIT_SECONDS)->toIso8601String(),
            ] : null,
            'eta' => self::eta($booking, $last),
            'stops' => self::stops($booking),
        ];
    }

    /** @return array{kind: string, minutes: int}|null */
    private static function eta(Booking $booking, ?TripLocationTrack $last): ?array
    {
        $kind = match (true) {
            $booking->status === 'ACCEPTED' && ! $booking->driver_arrived_at => 'PICKUP',
            $booking->status === 'BOARDED' => 'DROPOFF',
            default => null,
        };
        if (! $kind || ! $last) {
            return null;
        }
        $to = $kind === 'PICKUP' ? $booking->pickup_location : $booking->dropoff_location;

        return ['kind' => $kind, 'minutes' => app(TravelTimeService::class)->minutes($last->location, $to, Town::ofToda($booking->toda_id))];
    }

    /**
     * Pickups and drop-offs in the order they happen: finished stops by time, then the
     * remaining pickups (in booking order), then the remaining drop-offs, nearest to the
     * last pickup first. A solo ride is simply your pickup then your drop-off.
     *
     * @return list<array{kind: string, mine: bool, done: bool, at: ?string, location: ?array}>
     */
    private static function stops(Booking $mine): array
    {
        $bookings = Booking::where('trip_id', $mine->trip_id)->whereIn('status', self::ON_BOARD)->oldest()->get();
        $done = [];
        $pickups = [];
        $dropoffs = [];

        foreach ($bookings as $b) {
            $isMine = $b->id === $mine->id;
            foreach (['PICKUP' => [$b->boarded_at, $b->pickup_location, $b->pickup_address], 'DROPOFF' => [$b->dropped_off_at, $b->dropoff_location, $b->dropoff_address]] as $kind => [$at, $point, $address]) {
                $stop = [
                    'kind' => $kind,
                    'mine' => $isMine,
                    'done' => $at !== null,
                    'at' => $at?->toIso8601String(),
                    'location' => $isMine ? ['latitude' => $point->latitude, 'longitude' => $point->longitude, 'address' => $address] : null,
                    'point' => $point,
                ];
                if ($at !== null) {
                    $done[] = $stop;
                } elseif ($kind === 'PICKUP') {
                    $pickups[] = $stop;
                } else {
                    $dropoffs[] = $stop;
                }
            }
        }

        usort($done, fn ($a, $b) => strcmp($a['at'], $b['at']));
        $from = end($pickups)['point'] ?? (end($done)['point'] ?? null);
        if ($from) {
            usort($dropoffs, fn ($a, $b) => self::meters($from, $a['point']) <=> self::meters($from, $b['point']));
        }

        return array_map(function (array $s) {
            unset($s['point']);

            return $s;
        }, [...$done, ...$pickups, ...$dropoffs]);
    }

    /** Equirectangular distance: enough to order stops a few kilometres apart. */
    private static function meters($a, $b): float
    {
        $x = deg2rad($b->longitude - $a->longitude) * cos(deg2rad(($a->latitude + $b->latitude) / 2));
        $y = deg2rad($b->latitude - $a->latitude);

        return sqrt($x * $x + $y * $y) * 6371000;
    }
}
