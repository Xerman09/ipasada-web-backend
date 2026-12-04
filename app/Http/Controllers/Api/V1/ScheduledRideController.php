<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\RecurringRide;
use App\Models\ScheduledRide;
use App\Services\ScheduledRideService;
use App\Support\Assistance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Book ahead and regular rides (Phase 20): the passenger's side and the driver's side. */
class ScheduledRideController extends Controller
{
    public function __construct(private readonly ScheduledRideService $rides) {}

    // --- Passenger ----------------------------------------------------------------------------

    /** GET /passenger/scheduled-rides: upcoming rides, rides missed in the last day, and repeat rules. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $rides = ScheduledRide::with('driver:id,full_name')->where('passenger_id', $user->id)
            ->where(fn ($q) => $q->where('status', 'SCHEDULED')
                ->orWhere(fn ($q) => $q->whereIn('status', ['MISSED', 'DISPATCHED'])->where('pickup_at', '>=', now()->subDay())))
            ->orderBy('pickup_at')->limit(30)->get();

        return response()->json([
            'rides' => $rides->map->toPassengerApi()->values(),
            'repeats' => RecurringRide::where('passenger_id', $user->id)->where('is_active', true)->latest()->get()->map->toApi()->values(),
        ]);
    }

    /** POST /passenger/scheduled-rides {pickup_*, dropoff_*, pickup_note?, has_baggage?, pickup_at} */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->tripRules() + ['pickup_at' => ['required', 'date']]);
        $ride = $this->rides->book($request->user(), $data, Carbon::parse($data['pickup_at'])->timezone(config('app.timezone')));

        return response()->json(['message' => 'Ride booked for '.$ride->pickup_at->format('D, M j \a\t g:i A').'. We will remind you 30 minutes before.', 'ride' => $ride->toPassengerApi()], 201);
    }

    /** POST /passenger/scheduled-rides/{ride}/cancel */
    public function cancel(Request $request, ScheduledRide $ride): JsonResponse
    {
        abort_unless($ride->passenger_id === $request->user()->id, 404, 'Ride not found.');
        $this->rides->cancel($ride);

        return response()->json(['message' => 'Booked ride cancelled.']);
    }

    /** POST /passenger/recurring-rides {pickup_*, dropoff_*, days: [1..7], pickup_time: HH:MM, ends_on?} */
    public function storeRepeat(Request $request): JsonResponse
    {
        $data = $request->validate($this->tripRules() + [
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*' => ['integer', 'between:1,7'],
            'pickup_time' => ['required', 'date_format:H:i'],
            'ends_on' => ['nullable', 'date', 'after:today'],
        ], ['days.required' => 'Choose at least one day.']);
        $rule = $this->rides->createRepeat($request->user(), $data);

        return response()->json(['message' => 'Repeat ride saved. Rides are booked 2 days ahead.', 'repeat' => $rule->toApi()], 201);
    }

    /** DELETE /passenger/recurring-rides/{rule} */
    public function stopRepeat(Request $request, RecurringRide $rule): JsonResponse
    {
        abort_unless($rule->passenger_id === $request->user()->id, 404, 'Repeat ride not found.');
        $cancelled = $this->rides->stopRepeat($rule);

        return response()->json(['message' => 'Repeat ride stopped'.($cancelled ? " and {$cancelled} upcoming ".($cancelled === 1 ? 'ride' : 'rides').' cancelled.' : '.')]);
    }

    // --- Driver -------------------------------------------------------------------------------

    /** GET /driver/scheduled-rides: open booked rides in my TODA (next 2 days) and the ones I accepted. */
    public function driverIndex(Request $request): JsonResponse
    {
        return response()->json($this->rides->forDriver($request->user())->map(fn (ScheduledRide $r) => $r->toDriverApi($request->user()))->values());
    }

    /** POST /driver/scheduled-rides/{ride}/accept */
    public function accept(Request $request, ScheduledRide $ride): JsonResponse
    {
        $ride = $this->rides->claim($ride, $request->user());

        return response()->json(['message' => 'Accepted. It will come to you 10 minutes before pickup.', 'ride' => $ride->toDriverApi($request->user())]);
    }

    /** POST /driver/scheduled-rides/{ride}/release */
    public function release(Request $request, ScheduledRide $ride): JsonResponse
    {
        $this->rides->release($ride, $request->user());

        return response()->json(['message' => 'Released. Another driver can take it.']);
    }

    private function tripRules(): array
    {
        return [
            'pickup_latitude' => ['required', 'numeric', 'between:-90,90'],
            'pickup_longitude' => ['required', 'numeric', 'between:-180,180'],
            'pickup_address' => ['nullable', 'string', 'max:255'],
            'dropoff_latitude' => ['required', 'numeric', 'between:-90,90'],
            'dropoff_longitude' => ['required', 'numeric', 'between:-180,180'],
            'dropoff_address' => ['nullable', 'string', 'max:255'],
            'pickup_note' => ['nullable', 'string', 'max:200'],
            'has_baggage' => ['nullable', 'boolean'],
            // Phase 27: help needed on the ride.
            'assistance' => ['sometimes', 'array'],
            'assistance.*' => [Rule::in(array_keys(Assistance::NEEDS))],
        ];
    }
}
