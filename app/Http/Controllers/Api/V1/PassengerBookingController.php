<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Services\BookingOriginTrackerService;
use App\Services\DispatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        ]);
    }

    private function bookingPayload(Booking $booking): array
    {
        return [
            'id' => $booking->id,
            'status' => $booking->status,
            'trip_type' => $booking->trip_type,
            'trip_id' => $booking->trip_id,
            'has_baggage' => (bool) $booking->has_baggage,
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
