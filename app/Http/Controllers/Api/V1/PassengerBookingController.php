<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\RatingFeedback;
use App\Services\BookingOriginTrackerService;
use App\Services\DispatchService;
use App\Support\PassengerTripView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Passenger booking (Task 6.1). */
class PassengerBookingController extends Controller
{
    public function __construct(private readonly DispatchService $dispatch) {}

    /** POST /passenger/bookings; requires an Idempotency-Key header (one per booking attempt). */
    public function store(Request $request): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if ($key === '' || strlen($key) > 255) {
            return response()->json([
                'message' => 'Send an Idempotency-Key header (a new random value for each booking attempt) so a retry cannot book twice.',
                'reason' => 'IDEMPOTENCY_KEY_REQUIRED',
            ], 428);
        }

        abort_unless(Gate::allows('create', Booking::class), 403, $request->user()->passengerProfile?->is_suspended
            ? 'Your account is suspended from booking. Settle any unpaid no-show penalty or contact iTrike support.'
            : 'Only passenger accounts can book rides.');

        $data = $request->validate([
            'trip_type' => ['required', Rule::in(['IRIDE', 'WERIDE', 'WERIDE_SHARED'])],
            'pickup_latitude' => ['required', 'numeric', 'between:-90,90'],
            'pickup_longitude' => ['required', 'numeric', 'between:-180,180'],
            'dropoff_latitude' => ['required', 'numeric', 'between:-90,90'],
            'dropoff_longitude' => ['required', 'numeric', 'between:-180,180'],
            'pickup_address' => ['nullable', 'string', 'max:255'],
            'dropoff_address' => ['nullable', 'string', 'max:255'],
            'payment_method' => ['required', Rule::in(BookingOriginTrackerService::PAYMENT_METHODS)],
            'booker_latitude' => ['required', 'numeric', 'between:-90,90'],
            'booker_longitude' => ['required', 'numeric', 'between:-180,180'],
            'gps_accuracy_meters' => ['required', 'numeric', 'min:0'],
            'is_mock_gps' => ['required', 'boolean'],
            'has_baggage' => ['sometimes', 'boolean'],
            // A landmark or instruction for the driver, e.g. "blue gate beside the sari-sari store".
            'pickup_note' => ['nullable', 'string', 'max:200'],
        ]);

        $result = $this->dispatch->createBooking($request->user(), $data, $key);
        $booking = $result['booking'];

        return response()->json([
            'message' => $result['replayed'] ? 'This booking was already made.' : 'Booking received.',
            'booking' => $this->bookingPayload($booking),
            'fare' => $result['quote']?->toArray(),
            'dispatch' => $result['dispatch'],
        ], $result['replayed'] ? 200 : 201);
    }

    /** GET /passenger/bookings/{booking} */
    public function show(Booking $booking): JsonResponse
    {
        abort_unless(Gate::allows('view', $booking), 404, 'Booking not found.');

        return response()->json([
            'booking' => $this->bookingPayload($booking),
            'dispatch' => $this->dispatch->dispatchSummary($booking),
            'trip' => PassengerTripView::make($booking),
        ]);
    }

    /** POST /passenger/bookings/{booking}/rating {rating: 1-5, feedback?}: once, after the drop-off (Task 9.4). */
    public function rate(Request $request, Booking $booking): JsonResponse
    {
        abort_unless(Gate::allows('view', $booking), 404, 'Booking not found.');
        abort_unless($booking->status === 'COMPLETED' && $booking->trip_id, 422, 'You can rate your driver after you are dropped off.');
        abort_if(RatingFeedback::where('booking_id', $booking->id)->exists(), 409, 'You already rated this ride. Thank you!');

        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'feedback' => ['nullable', 'string', 'max:500'],
        ], ['rating.between' => 'Choose 1 to 5 stars.']);

        $driverId = $booking->trip->driver_id;
        $rating = DB::transaction(function () use ($booking, $data, $driverId) {
            $rating = RatingFeedback::create([
                'booking_id' => $booking->id,
                'passenger_id' => $booking->passenger_id,
                'driver_id' => $driverId,
                'rating' => $data['rating'],
                'feedback_text' => filled($data['feedback'] ?? null) ? trim($data['feedback']) : null,
            ]);
            DriverProfile::where('user_id', $driverId)->update([
                'rating_avg' => round((float) RatingFeedback::where('driver_id', $driverId)->avg('rating'), 2),
            ]);

            return $rating;
        });

        return response()->json(['message' => 'Thanks for rating your ride.', 'rating' => $rating->rating], 201);
    }

    private function bookingPayload(Booking $booking): array
    {
        return [
            'pickup' => ['latitude' => $booking->pickup_location->latitude, 'longitude' => $booking->pickup_location->longitude, 'address' => $booking->pickup_address],
            'dropoff' => ['latitude' => $booking->dropoff_location->latitude, 'longitude' => $booking->dropoff_location->longitude, 'address' => $booking->dropoff_address],
            // The public live view (web) that "Share live trip" sends to family and friends.
            // Same base as the links in SOS texts (TRACKING_BASE_URL).
            'share_url' => rtrim((string) config('services.tracking.base_url'), '/').'/'.$booking->share_token,
            'rating' => RatingFeedback::where('booking_id', $booking->id)->value('rating'),
            'id' => $booking->id,
            'status' => $booking->status,
            'trip_type' => $booking->trip_type,
            'trip_id' => $booking->trip_id,
            'has_baggage' => (bool) $booking->has_baggage,
            'pickup_note' => $booking->pickup_note,
            // Shown to the passenger only; the driver must ask for it at pickup.
            'boarding_pin' => $booking->boarding_pin,
            'share_token' => $booking->share_token,
            'calculated_fare' => (float) $booking->calculated_fare,
            'discount_type' => $booking->discount_type,
            'discount_amount_applied' => (float) $booking->discount_amount_applied,
            'origin_risk_score' => $booking->origin_risk_score,
            'created_at' => $booking->created_at,
        ];
    }
}
