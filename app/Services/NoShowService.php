<?php

namespace App\Services;

use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Models\Booking;
use App\Models\PassengerProfile;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Services\Payments\RidePaymentService;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Geofenced no-show protection (Task 6.4).
 *
 * A driver may mark a passenger as a no-show only after waiting at least 5 minutes since
 * arriving, while standing within 50 m of the pickup. The passenger is charged a
 * ₱25.00 penalty and a strike (3 strikes suspends booking), and a driver whose trip
 * ends up empty gets their #1 place in the terminal queue back.
 */
class NoShowService
{
    public const WAIT_SECONDS = 300;

    public const MAX_DISTANCE_METERS = 50;

    public const PENALTY = 25.00;

    public const STRIKES_TO_SUSPEND = 3;

    public function __construct(
        private readonly FareCalculatorService $fares,
        private readonly TerminalQueueService $queue,
        private readonly ActivityLoggerService $logger,
    ) {}

    /**
     * @return array{penalty: float, strikes: int, suspended: bool, queue_restored: bool}
     */
    public function markNoShow(User $driver, Booking $booking, Point $driverLocation, bool $isMockGps): array
    {
        $trip = $booking->trip;
        abort_unless($trip && $trip->driver_id === $driver->id, 404, 'Booking not found.');
        abort_unless($booking->status === 'ACCEPTED', 409, 'Only a passenger who has not boarded can be marked as a no-show.');

        if ($isMockGps) {
            $this->logger->log('no_show_mock_gps_blocked', $booking, null, ['driver_id' => $driver->id]);
            abort(422, 'Turn off mock location apps. This attempt was recorded.');
        }

        if (! $booking->driver_arrived_at) {
            abort(422, 'Tap "Arrived" at the pickup first, then wait 5 minutes.');
        }
        $waited = (int) $booking->driver_arrived_at->diffInSeconds(now(), true);
        if ($waited < self::WAIT_SECONDS) {
            $left = self::WAIT_SECONDS - $waited;
            abort(422, sprintf('Wait %d:%02d more before marking a no-show.', intdiv($left, 60), $left % 60));
        }

        $distance = $this->fares->distanceMeters($driverLocation, $booking->pickup_location);
        if ($distance > self::MAX_DISTANCE_METERS) {
            abort(422, sprintf('You are %d m from the pickup point. Be within %d m to mark a no-show.', (int) round($distance), self::MAX_DISTANCE_METERS));
        }

        $result = DB::transaction(function () use ($booking, $trip, $distance, $waited) {
            $booking->update(['status' => 'NO_SHOW']);
            $booking->payments()->where('status', 'PENDING')->update(['status' => 'FAILED']);
            app(PitakaService::class)->release($booking);   // Phase 45.5: the held fare goes back

            $profile = PassengerProfile::firstOrCreate(['user_id' => $booking->passenger_id]);
            $profile = PassengerProfile::whereKey($profile->id)->lockForUpdate()->first();
            $strikes = $profile->no_show_strike_count + 1;
            $profile->update([
                'unpaid_penalty_balance' => round((float) $profile->unpaid_penalty_balance + self::PENALTY, 2),
                'no_show_strike_count' => $strikes,
                'is_suspended' => $profile->is_suspended || $strikes >= self::STRIKES_TO_SUSPEND,
            ]);

            // Nobody else is riding or waiting: the trip is over before it started.
            $tripEmpty = ! $trip->bookings()->whereIn('status', ['ACCEPTED', 'BOARDED', 'COMPLETED'])->exists();
            if ($tripEmpty) {
                $trip->update(['status' => 'CANCELLED']);
            }

            $this->logger->log('booking_no_show', $booking, null, [
                'driver_id' => $trip->driver_id, 'waited_seconds' => $waited, 'distance_meters' => round($distance, 1),
                'penalty' => self::PENALTY, 'strikes' => $strikes,
            ]);

            return ['strikes' => $strikes, 'suspended' => $strikes >= self::STRIKES_TO_SUSPEND, 'trip_empty' => $tripEmpty];
        });

        // Phase 33.3: a fare paid ahead by GCash / Maya goes back; the no-show fee is charged separately.
        app(RidePaymentService::class)->releaseUnridden($booking, 'Passenger was marked a no-show.');

        // Driver protection: an empty trip gives the driver their #1 spot back.
        $restored = false;
        if ($result['trip_empty']) {
            $slot = TerminalQueue::where('driver_id', $trip->driver_id)->where('status', 'ON_TRIP')->latest('updated_at')->first();
            if ($slot) {
                $restored = $this->queue->restoreToFront($slot, 'NO_SHOW_PROTECTED', "Passenger no-show on booking {$booking->id}; driver keeps #1.");
                if ($restored) {
                    TerminalQueueUpdated::safeDispatch($slot->terminal_id, 'no_show_restored');
                }
            }
        }

        TripStatusChanged::safeDispatch($trip->fresh(), 'PASSENGER_NO_SHOW', $booking->fresh());
        rescue(fn () => app(RidePushService::class)->noShow($booking), report: true);

        return [
            'penalty' => self::PENALTY,
            'strikes' => $result['strikes'],
            'suspended' => $result['suspended'],
            'queue_restored' => $restored,
        ];
    }
}
