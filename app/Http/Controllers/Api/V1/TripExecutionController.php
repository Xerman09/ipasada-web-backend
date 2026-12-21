<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\QueueLog;
use App\Models\TerminalQueue;
use App\Models\Trip;
use App\Services\AchievementService;
use App\Services\ActivityLoggerService;
use App\Services\DropoffFareService;
use App\Services\ErrandService;
use App\Services\IncentiveService;
use App\Services\NoShowService;
use App\Services\PitakaService;
use App\Services\PushNotificationService;
use App\Services\RidePushService;
use App\Services\SettlementService;
use App\Services\TripSafetyService;
use App\Support\StepTime;
use App\Support\Text;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Trip execution and the boarding PIN handshake (Task 6.3). Routes: auth:sanctum,
 * role:DRIVER, driver.approved. Only the trip's own driver can act on it.
 */
class TripExecutionController extends Controller
{
    /** Wrong PIN tries per booking before a 15-minute lockout (a 4-digit PIN must not be guessable). */
    public const MAX_PIN_ATTEMPTS = 5;

    public function __construct(private readonly ActivityLoggerService $logger) {}

    /**
     * POST /driver/trips/{trip}/arrive {booking_id?}: the driver is at the pickup. Starts that
     * passenger's 5-minute wait. booking_id is needed only when several passengers wait.
     */
    public function arrive(Request $request, Trip $trip): JsonResponse
    {
        $this->assertOwnTrip($request, $trip);
        abort_unless(in_array($trip->status, ['ASSIGNED', 'DRIVER_ARRIVED', 'IN_PROGRESS'], true), 409, 'This trip is already finished.');
        $data = $request->validate(['booking_id' => ['nullable', 'uuid']]);

        $waiting = $trip->bookings()->where('status', 'ACCEPTED')->whereNull('driver_arrived_at')
            ->when($data['booking_id'] ?? null, fn ($q, $id) => $q->whereKey($id))->get();
        if ($waiting->isEmpty()) {
            abort(409, 'No passenger on this trip is waiting to be picked up.');
        }
        if ($waiting->count() > 1) {
            abort(422, 'Several passengers are waiting. Send booking_id for the pickup you are at.');
        }

        $booking = $waiting->first();
        DB::transaction(function () use ($trip, $booking) {
            $booking->update(['driver_arrived_at' => now()]);
            if ($trip->status === 'ASSIGNED') {
                $trip->update(['status' => 'DRIVER_ARRIVED']);
            }
        });

        TripStatusChanged::safeDispatch($trip->fresh(), 'DRIVER_ARRIVED', $booking->fresh());
        rescue(fn () => app(RidePushService::class)->arrived($booking), report: true);

        return response()->json([
            'message' => 'Arrival recorded. The passenger has 5 minutes to board.',
            'trip_status' => $trip->fresh()->status,
            'booking_id' => $booking->id,
            'wait_ends_at' => $booking->fresh()->driver_arrived_at->addSeconds(TripStatusChanged::WAIT_SECONDS)->toIso8601String(),
        ]);
    }

    /** POST /driver/bookings/{booking}/pickup {boarding_pin}: the passenger tells the driver their PIN. */
    public function pickup(Request $request, Booking $booking): JsonResponse
    {
        $trip = $this->tripOf($request, $booking);
        $data = $request->validate(
            ['boarding_pin' => ['required', 'string', 'regex:/^\d{4}$/'], ...StepTime::rules()],
            ['boarding_pin.regex' => 'The boarding PIN is 4 digits.'],
        );
        abort_unless($booking->status === 'ACCEPTED', 409, $booking->status === 'BOARDED' ? 'This passenger is already on board.' : 'This booking cannot be picked up.');
        abort_if($booking->errand()->exists(), 422, 'This is a pabili or padala. Take a photo at pickup instead of asking for a PIN.');

        $limiterKey = 'boarding-pin:'.$booking->id;
        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_PIN_ATTEMPTS)) {
            return response()->json([
                'message' => 'Too many wrong PINs. Ask the passenger to show the PIN in their iTrike app, then try again in '.ceil(RateLimiter::availableIn($limiterKey) / 60).' minute(s).',
                'reason' => 'PIN_LOCKED',
            ], 429);
        }

        if (! hash_equals($booking->boarding_pin, $data['boarding_pin'])) {
            RateLimiter::hit($limiterKey, 900);
            if (RateLimiter::attempts($limiterKey) >= self::MAX_PIN_ATTEMPTS) {
                $this->logger->log('boarding_pin_locked', $booking, null, ['driver_id' => $request->user()->id]);
            }

            return response()->json(['message' => 'Invalid Boarding PIN. Boarding denied.', 'reason' => 'INVALID_PIN'], 422);
        }

        RateLimiter::clear($limiterKey);
        $at = StepTime::of($request, $booking->driver_arrived_at);
        DB::transaction(function () use ($trip, $booking, $at) {
            $booking->update(['status' => 'BOARDED', 'boarded_at' => $at]);
            if ($trip->status !== 'IN_PROGRESS') {
                $trip->update(['status' => 'IN_PROGRESS', 'started_at' => $trip->started_at ?? $at]);
            }
        });
        $this->logLate('boarded', $booking, $at);

        TripStatusChanged::safeDispatch($trip->fresh(), 'PASSENGER_BOARDED', $booking->fresh());
        // Phase 19: text the passenger's emergency contacts a live link, if they turned it on.
        rescue(fn () => app(TripSafetyService::class)->shareTripStarted($booking->fresh(['passenger', 'trip.vehicle'])), report: true);

        return response()->json(['message' => 'PIN confirmed. Passenger on board.', 'booking_status' => 'BOARDED', 'trip_status' => 'IN_PROGRESS']);
    }

    /**
     * POST /driver/bookings/{booking}/errand-pickup {photo, item_cost?} (Phase 24): a photo of the
     * parcel, or of the items bought with the receipt, and for pabili what they cost.
     */
    public function errandPickup(Request $request, Booking $booking, ErrandService $errands): JsonResponse
    {
        $trip = $this->tripOf($request, $booking);
        abort_unless($booking->errand, 404, 'This booking is not a pabili or padala.');
        abort_unless($booking->status === 'ACCEPTED', 409, $booking->status === 'BOARDED' ? 'This errand is already picked up.' : 'This errand cannot be picked up.');
        $data = $request->validate([
            'photo' => ['required', 'image', 'max:8192'],
            'item_cost' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            ...StepTime::rules(),
        ], ['photo.required' => 'Take a photo of the items or parcel first.']);

        $at = StepTime::of($request, $booking->driver_arrived_at);
        $errand = $errands->pickUp($booking, $request->file('photo'), isset($data['item_cost']) ? (float) $data['item_cost'] : null, $at);
        $this->logLate('errand_picked_up', $booking, $at);
        $this->logger->log('errand_picked_up', $booking, null, ['kind' => $errand->kind, 'item_cost' => $errand->item_cost]);
        rescue(fn () => $errands->textDeliveryCode($booking, $errand), report: true);
        TripStatusChanged::safeDispatch($trip->fresh(), 'PASSENGER_BOARDED', $booking->fresh());
        $p = $booking->passenger;
        rescue(fn () => app(PushNotificationService::class)->send($p, Text::for($p, $errand->kind === 'PABILI' ? 'Your items are bought' : 'Your parcel is picked up'),
            $errand->kind === 'PABILI'
                ? Text::for($p, 'Items cost {amount}. Your driver is on the way.', ['amount' => '₱'.number_format((float) $errand->item_cost, 2)])
                : Text::for($p, 'Your driver is on the way to {place}.', ['place' => $booking->dropoff_address ?? 'the drop-off']),
            ['type' => 'ERRAND', 'booking_id' => $booking->id]), report: true);

        return response()->json(['message' => 'Pickup photo saved. Errand on the way.', 'booking_status' => 'BOARDED', 'trip_status' => 'IN_PROGRESS', 'errand' => $errand->toApi($booking->fresh())]);
    }

    /**
     * POST /driver/bookings/{booking}/dropoff {photo?, delivery_code?}: an errand needs a delivery
     * photo (Phase 24), and a padala the receiver's code (Phase 38.1), checked before the photo is kept.
     */
    public function dropoff(Request $request, Booking $booking, ErrandService $errands, DropoffFareService $dropoffFares): JsonResponse
    {
        $trip = $this->tripOf($request, $booking);
        abort_unless($booking->status === 'BOARDED', 409, 'Only a passenger on board can be dropped off.');
        $request->validate(StepTime::rules());
        $at = StepTime::of($request, $booking->boarded_at);
        // Phase 39.4: a text ride to an unknown place: the driver enters the fare, up to the limit.
        if ($dropoffFares->needsFare($booking)) {
            $data = $request->validate([
                'fare' => ['nullable', 'numeric', 'min:0', 'max:5000'],
                'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            ]);
            $here = isset($data['latitude'], $data['longitude']) ? new Point((float) $data['latitude'], (float) $data['longitude'], 4326) : null;
            if (! isset($data['fare'])) {
                return response()->json(['message' => 'Enter the fare for this ride.', 'reason' => 'FARE_REQUIRED'] + $dropoffFares->limit($booking, $here, $at), 422);
            }
            try {
                $dropoffFares->setFare($booking, (float) $data['fare'], $here, $at);
            } catch (\DomainException $e) {
                return response()->json(['message' => $e->getMessage(), 'reason' => 'FARE_TOO_HIGH'] + $dropoffFares->limit($booking, $here, $at), 422);
            }
            $booking->refresh();
        }
        $errand = $booking->errand;
        if ($errand && $errands->needsCode($errand)) {
            $refused = $this->checkDeliveryCode($request, $booking, (string) $errand->delivery_code);
            if ($refused) {
                return $refused;
            }
        }
        if ($errand) {
            $request->validate(['photo' => ['required', 'image', 'max:8192']], ['photo.required' => 'Take a photo of the delivery first.']);
            $errand = $errands->deliver($booking, $request->file('photo'), $at);
        }

        // Phase 45.5: a Pitaka fare is taken with the drop-off, so the driver knows not to collect it.
        $pitaka = DB::transaction(function () use ($booking, $at) {
            $booking->update(['status' => 'COMPLETED', 'dropped_off_at' => $at]);

            return app(PitakaService::class)->payAtDropOff($booking);
        });
        $this->logLate('dropped_off', $booking, $at);
        TripStatusChanged::safeDispatch($trip, 'PASSENGER_DROPPED_OFF', $booking->fresh());
        rescue(fn () => app(RidePushService::class)->droppedOff($booking->fresh()), report: true);
        // Phase 22: goals, streaks and boosts reached with this passenger.
        $bonuses = rescue(fn () => app(IncentiveService::class)->onDropOff($booking->fresh()), collect());
        // Phase 42: the passenger's badges. The driver's wait until the trip is completed.
        rescue(fn () => app(AchievementService::class)->onDropOff($booking->fresh()));

        return response()->json([
            'message' => 'Passenger dropped off.',
            'booking_status' => 'COMPLETED',
            'fare' => (float) $booking->calculated_fare,
            // Phase 24: for pabili, collect the fare and the items' cost.
            // What GCash, Maya or Pitaka already paid is never collected again.
            'amount_due' => $errand ? $errand->amountDue($booking) : round(max(0, (float) $booking->calculated_fare - $booking->paidInApp()), 2),
            'paid_by_pitaka' => $pitaka,
            'bonus' => round((float) $bonuses->sum('amount'), 2),
            'passengers_remaining' => $trip->bookings()->whereIn('status', ['ACCEPTED', 'BOARDED'])->count(),
        ]);
    }

    /** Phase 39.4: GET /driver/bookings/{booking}/fare-limit?latitude&longitude: the most the driver may charge now. */
    public function fareLimit(Request $request, Booking $booking, DropoffFareService $dropoffFares): JsonResponse
    {
        $this->tripOf($request, $booking);
        abort_unless($dropoffFares->needsFare($booking), 409, 'This ride already has its fare.');
        $data = $request->validate(['latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180']]);
        $here = isset($data['latitude'], $data['longitude']) ? new Point((float) $data['latitude'], (float) $data['longitude'], 4326) : null;

        return response()->json($dropoffFares->limit($booking, $here) + ['minimum' => (float) $booking->calculated_fare]);
    }

    /**
     * POST /driver/bookings/{booking}/no-show {latitude, longitude, is_mock_gps} (Task 6.4):
     * after a 5-minute wait, within 50 m of the pickup.
     */
    public function noShow(Request $request, Booking $booking, NoShowService $noShows): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'is_mock_gps' => ['required', 'boolean'],
        ]);

        $result = $noShows->markNoShow($request->user(), $booking, new Point((float) $data['latitude'], (float) $data['longitude'], 4326), $request->boolean('is_mock_gps'));

        return response()->json([
            'message' => $result['queue_restored']
                ? 'Marked as a no-show. You keep your #1 place in the queue.'
                : 'Marked as a no-show.',
            'booking_status' => 'NO_SHOW',
            'passenger_penalty' => $result['penalty'],
            'queue_restored' => $result['queue_restored'],
        ]);
    }

    /**
     * POST /driver/trips/{trip}/complete: every passenger must be dropped off (or marked a
     * no-show) first. The driver is released and rejoins a queue to get the next ride.
     */
    public function complete(Request $request, Trip $trip, SettlementService $settlement): JsonResponse
    {
        $this->assertOwnTrip($request, $trip);
        abort_unless($trip->status === 'IN_PROGRESS', 409, $trip->status === 'COMPLETED' ? 'This trip is already completed.' : 'Pick up a passenger before completing the trip.');

        $open = $trip->bookings()->whereIn('status', ['ACCEPTED', 'BOARDED'])->count();
        abort_if($open > 0, 409, "Drop off every passenger first ({$open} still on this trip).");
        $request->validate(StepTime::rules());
        $lastDropOff = $trip->bookings()->max('dropped_off_at');
        $at = StepTime::of($request, $lastDropOff ? Carbon::parse($lastDropOff) : $trip->started_at);

        DB::transaction(function () use ($trip, $at) {
            $trip->update(['status' => 'COMPLETED', 'completed_at' => $at]);
            $trip->driver->driverProfile?->increment('total_trips');

            // Release the tricycle: the ON_TRIP queue slot closes; the driver joins a queue again for the next ride.
            TerminalQueue::where('driver_id', $trip->driver_id)->where('status', 'ON_TRIP')->get()->each(function (TerminalQueue $slot) use ($trip) {
                $slot->update(['status' => 'OFFLINE']);
                QueueLog::create(['terminal_id' => $slot->terminal_id, 'driver_id' => $trip->driver_id, 'event' => 'TRIP_COMPLETED', 'notes' => "Completed trip {$trip->id}."]);
            });
        });

        $this->logLate('trip_completed', $trip, $at);
        TripStatusChanged::safeDispatch($trip->fresh(), 'TRIP_COMPLETED');
        if ($trip->terminal_id) {
            TerminalQueueUpdated::safeDispatch($trip->terminal_id, 'trip_completed');
        }

        // Task 6.5: commission comes out of the driver's credit wallet.
        $commission = $settlement->settleTrip($trip->fresh());
        rescue(fn () => app(AchievementService::class)->check($trip->driver));   // Phase 42
        $wallet = $trip->driver->wallet()->first();
        $completed = $trip->bookings()->where('status', 'COMPLETED');

        return response()->json([
            'message' => $wallet?->is_locked
                ? 'Trip completed. Your wallet is below ₱0.00, so top up before joining a queue again.'
                : 'Trip completed. Rejoin a terminal queue for your next ride.',
            'trip_status' => 'COMPLETED',
            'passengers' => $completed->count(),
            'gross_fare' => round((float) $completed->sum('calculated_fare'), 2),
            'commission' => $commission ? (float) $commission->commission_amount : 0.0,
            'wallet' => $wallet ? ['balance' => (float) $wallet->balance, 'is_locked' => $wallet->is_locked] : null,
        ]);
    }

    /** Phase 40.1: a step saved on the phone without signal and sent later is noted, for disputes. */
    /** Phase 38.1: the receiver's code, locked like the boarding PIN after too many wrong tries. */
    private function checkDeliveryCode(Request $request, Booking $booking, string $code): ?JsonResponse
    {
        $data = $request->validate(
            ['delivery_code' => ['required', 'string', 'regex:/^\d{4}$/']],
            ['delivery_code.required' => 'Ask the receiver for the 4-digit code they got by text.', 'delivery_code.regex' => 'The delivery code is 4 digits.'],
        );
        $limiterKey = 'delivery-code:'.$booking->id;
        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_PIN_ATTEMPTS)) {
            return response()->json([
                'message' => 'Too many wrong codes. Ask the sender to read the code from their iPasada app, then try again in '.ceil(RateLimiter::availableIn($limiterKey) / 60).' minute(s).',
                'reason' => 'PIN_LOCKED',   // the rider app's offline queue shows this to the driver instead of retrying
            ], 429);
        }
        if (! hash_equals($code, $data['delivery_code'])) {
            RateLimiter::hit($limiterKey, 900);
            if (RateLimiter::attempts($limiterKey) >= self::MAX_PIN_ATTEMPTS) {
                $this->logger->log('delivery_code_locked', $booking, null, ['driver_id' => $request->user()->id]);
            }

            return response()->json(['message' => 'Wrong delivery code. Check it with the receiver.', 'reason' => 'INVALID_DELIVERY_CODE'], 422);
        }
        RateLimiter::clear($limiterKey);

        return null;
    }

    private function logLate(string $step, Booking|Trip $model, Carbon $at): void
    {
        $delay = StepTime::delay($at);
        if ($delay >= StepTime::LOG_AFTER_SECONDS) {
            $this->logger->log('trip_step_sent_late', $model, null, ['step' => $step, 'happened_at' => $at->toIso8601String(), 'delay_seconds' => $delay]);
        }
    }

    private function assertOwnTrip(Request $request, Trip $trip): void
    {
        abort_unless($trip->driver_id === $request->user()->id, 404, 'Trip not found.');
    }

    private function tripOf(Request $request, Booking $booking): Trip
    {
        $trip = $booking->trip;
        abort_unless($trip && $trip->driver_id === $request->user()->id, 404, 'Booking not found.');

        return $trip;
    }
}
