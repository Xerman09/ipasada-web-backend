<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\Errand;
use App\Models\ErrandRefund;
use App\Models\RatingFeedback;
use App\Models\TripMessage;
use App\Models\User;
use App\Services\AchievementService;
use App\Services\BookingOriginTrackerService;
use App\Services\DispatchService;
use App\Services\ErrandRefundService;
use App\Services\Payments\RidePaymentService;
use App\Services\TripSafetyService;
use App\Support\Assistance;
use App\Support\PassengerTripView;
use App\Support\Payments\GatewayError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Passenger booking (Task 6.1). */
class PassengerBookingController extends Controller
{
    public function __construct(private readonly DispatchService $dispatch) {}

    /**
     * GET /passenger/bookings?page=&per_page=: the passenger's rides, newest first (ride history).
     * Open a ride with GET /passenger/bookings/{id} for the live view and the boarding PIN.
     */
    public function index(Request $request): JsonResponse
    {
        $bookings = Booking::where('passenger_id', $request->user()->id)
            ->with(['trip.driver:id,full_name', 'trip.vehicle:id,plate_number', 'errand.refund'])
            ->latest()
            ->paginate(min(50, max(1, (int) $request->query('per_page', 20))));
        $ratings = RatingFeedback::whereIn('booking_id', $bookings->getCollection()->pluck('id'))->pluck('rating', 'booking_id');
        $refunds = self::refunds($bookings->getCollection()->pluck('id')->all());

        return response()->json([
            'data' => $bookings->getCollection()->map(fn (Booking $b) => self::historyRow($b, $ratings[$b->id] ?? null, $refunds[$b->id] ?? null))->values(),
            'meta' => ['current_page' => $bookings->currentPage(), 'last_page' => $bookings->lastPage(), 'total' => $bookings->total()],
        ]);
    }

    /** One ride as the passenger's history and data export show it; never the boarding PIN. */
    /** Applied fare refunds per booking: [booking_id => ['amount' => .., 'refunded_at' => ..]]. */
    public static function refunds(array $bookingIds): array
    {
        if (! $bookingIds) {
            return [];
        }

        return DB::table('money_adjustments as a')->join('payments as p', 'p.id', '=', 'a.payment_id')
            ->where('a.kind', 'PASSENGER_REFUND')->where('a.status', 'APPLIED')->whereIn('p.booking_id', $bookingIds)
            ->selectRaw('p.booking_id, SUM(a.amount) AS amount, MAX(a.decided_at) AS refunded_at')->groupBy('p.booking_id')->get()
            ->mapWithKeys(fn ($r) => [$r->booking_id => ['amount' => (float) $r->amount, 'refunded_at' => $r->refunded_at ? Carbon::parse($r->refunded_at)->toIso8601String() : null]])
            ->all();
    }

    public static function historyRow(Booking $b, ?int $rating, ?array $refund = null): array
    {
        return [
            'id' => $b->id,
            'status' => $b->status,
            'trip_type' => $b->trip_type,
            'pickup' => ['latitude' => $b->pickup_location->latitude, 'longitude' => $b->pickup_location->longitude, 'address' => $b->pickup_address],
            'dropoff' => ['latitude' => $b->dropoff_location->latitude, 'longitude' => $b->dropoff_location->longitude, 'address' => $b->dropoff_address],
            'fare' => (float) $b->calculated_fare,
            'discount_amount_applied' => (float) $b->discount_amount_applied,
            'rating' => $rating,
            'driver' => $b->trip ? [
                'first_name' => $b->trip->driver ? Str::before($b->trip->driver->full_name, ' ') : null,
                'plate_number' => $b->trip->vehicle?->plate_number,
            ] : null,
            'created_at' => $b->created_at?->toIso8601String(),
            'dropped_off_at' => $b->dropped_off_at?->toIso8601String(),
            'refund' => $refund,
            // Phase 38.2: a pabili's item cost and its item refund, asked from the ride history.
            'errand' => $b->errand ? [
                'kind' => $b->errand->kind,
                'items' => $b->errand->items,
                'item_cost' => $b->errand->item_cost !== null ? (float) $b->errand->item_cost : null,
                'item_refund' => $b->errand->refund?->toApi(),
                'can_ask_refund' => ErrandRefundService::canAsk($b),
            ] : null,
        ];
    }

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
            // Phase 27: help needed (wheelchair, senior, a lot of baggage); a wheelchair needs a solo ride.
            'assistance' => ['sometimes', 'array'],
            'assistance.*' => [Rule::in(array_keys(Assistance::NEEDS))],
            // A landmark or instruction for the driver, e.g. "blue gate beside the sari-sari store".
            'pickup_note' => ['nullable', 'string', 'max:200'],
            // Phase 23: one reward per ride, points or a voucher.
            'use_points' => ['sometimes', 'boolean'],
            'voucher_id' => ['nullable', 'uuid', 'prohibited_if:use_points,true,1'],
            // Phase 24: pabili (buy and bring) or padala (carry a parcel); always a solo trip.
            'errand' => ['sometimes', 'array'],
            'errand.kind' => ['required_with:errand', Rule::in(Errand::KINDS)],
            'errand.items' => ['required_with:errand', 'string', 'min:3', 'max:500'],
            'errand.budget' => ['nullable', 'numeric', 'min:1', 'max:100000'],
            'errand.recipient_name' => ['nullable', 'string', 'max:120'],
            'errand.recipient_phone' => ['nullable', 'string', 'regex:/^(\+?63|0)9\d{9}$/'],
        ], ['errand.recipient_phone.regex' => 'Enter a mobile number like 09171234567.']);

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
            'safety' => $this->safetyPayload($booking),
            'payment' => app(RidePaymentService::class)->summary($booking),
        ]);
    }

    /**
     * Phase 33.3: GET /bookings/{booking}/payment. For a GCash / Maya ride a driver has accepted,
     * the checkout link to open (a new one if the last expired or failed).
     */
    public function payment(Booking $booking, RidePaymentService $rides): JsonResponse
    {
        abort_unless(Gate::allows('view', $booking) && $booking->passenger_id === auth()->id(), 404, 'Booking not found.');
        try {
            $checkout = $rides->checkoutFor($booking);
        } catch (GatewayError) {
            return response()->json(['message' => 'GCash and Maya are not answering right now. Try again, or pay the driver in cash.', 'reason' => 'GATEWAY_UNAVAILABLE'], 503);
        }

        return response()->json([
            'payment' => $rides->summary($booking),
            'checkout_url' => $checkout?->checkout_url,
        ]);
    }

    /**
     * Phase 38.1: the sender sees the padala's delivery code, to pass on if the text is late.
     * Phase 38.2: a pabili's item refund, and whether one can still be asked.
     */
    private function errandPayload(Booking $booking): ?array
    {
        $errand = $booking->errand;
        if (! $errand) {
            return null;
        }
        $own = $booking->passenger_id === auth()->id();

        return $errand->toApi($booking) + [
            'delivery_code' => $own ? $errand->delivery_code : null,
            'item_refund' => $errand->refund?->toApi(),
            'can_ask_refund' => $own && ErrandRefundService::canAsk($booking),
        ];
    }

    /** POST /passenger/bookings/{booking}/item-refund {reason, amount?, note} (Phase 38.2) */
    public function itemRefund(Request $request, Booking $booking, ErrandRefundService $refunds): JsonResponse
    {
        abort_unless($booking->passenger_id === $request->user()->id, 404, 'Booking not found.');
        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(ErrandRefund::REASONS))],
            'amount' => ['nullable', 'numeric', 'min:1', 'max:100000'],
            'note' => ['required', 'string', 'min:10', 'max:500'],
        ], ['note.min' => 'Tell us what was wrong in at least 10 characters.']);
        try {
            $refund = $refunds->request($request->user(), $booking, $data['reason'], isset($data['amount']) ? (float) $data['amount'] : null, trim($data['note']));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Sent. We will look at the photos and tell you within 2 days.', 'item_refund' => $refund->toApi()], 201);
    }

    /** Phase 19: an open "Is everything OK?" check, and the ride chat. */
    private function safetyPayload(Booking $booking): array
    {
        $user = auth()->user();
        $safety = app(TripSafetyService::class);
        $check = $booking->trip ? $safety->openCheckFor($booking->trip, $user) : null;

        return [
            'ride_check' => $check?->toApi($user),
            'can_chat' => (bool) $booking->trip_id && $safety->canChat($booking),
            'unread_messages' => TripMessage::where('booking_id', $booking->id)->where('sender_role', 'DRIVER')->whereNull('read_at')->count(),
        ];
    }

    /**
     * POST /passenger/bookings/{id}/cancel: cancel while still looking for a driver. Free; once a
     * driver has accepted, the passenger talks to the driver instead (a no-show rule applies).
     */
    public function cancel(Booking $booking): JsonResponse
    {
        abort_unless(Gate::allows('view', $booking), 404, 'Booking not found.');
        $this->dispatch->cancelByPassenger($booking);

        return response()->json(['message' => 'Booking cancelled. You were not charged.', 'booking' => $this->bookingPayload($booking->fresh())]);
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
        rescue(fn () => app(AchievementService::class)->check(User::findOrFail($driverId)));   // Phase 42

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
            'assistance' => $booking->assistance ?? [],
            'pickup_note' => $booking->pickup_note,
            // Shown to the passenger only; the driver must ask for it at pickup.
            'boarding_pin' => $booking->boarding_pin,
            'share_token' => $booking->share_token,
            'calculated_fare' => (float) $booking->calculated_fare,
            'discount_type' => $booking->discount_type,
            'discount_amount_applied' => (float) $booking->discount_amount_applied,
            'reward_discount' => (float) $booking->reward_discount,
            'reward_points' => (int) $booking->reward_points,
            'errand' => $this->errandPayload($booking),
            'origin_risk_score' => $booking->origin_risk_score,
            'created_at' => $booking->created_at,
        ];
    }
}
