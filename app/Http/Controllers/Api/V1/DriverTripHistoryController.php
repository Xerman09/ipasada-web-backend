<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Trip;
use App\Models\TripMessage;
use App\Services\DriverLocationService;
use App\Services\TripSafetyService;
use App\Support\DriverBookingView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /driver/trips: the driver's recent trips, with passengers anonymised after 24 hours (Task 7.3). */
class DriverTripHistoryController extends Controller
{
    /**
     * GET /driver/trips/current (Task 9.6): the trip the driver is on now, with every
     * passenger's stop and step, or {trip: null}. The rider app's active-trip screen and
     * background tracking start from this, so a restarted app picks the trip up again.
     */
    public function current(Request $request): JsonResponse
    {
        $trip = Trip::where('driver_id', $request->user()->id)
            ->whereIn('status', DriverLocationService::ACTIVE_TRIP_STATUSES)
            ->with(['bookings' => fn ($q) => $q->where('status', '!=', 'CANCELLED')->orderBy('created_at'), 'bookings.passenger:id,full_name', 'bookings.errand', 'bookings.payments', 'terminal:id,name'])
            ->latest()->first();

        if (! $trip) {
            return response()->json(['trip' => null]);
        }

        return response()->json(['trip' => [
            'id' => $trip->id,
            'trip_type' => $trip->trip_type,
            'status' => $trip->status,
            'terminal' => $trip->terminal ? ['id' => $trip->terminal->id, 'name' => $trip->terminal->name] : null,
            'started_at' => $trip->started_at?->toIso8601String(),
            'bookings' => $trip->bookings->map(fn ($b) => DriverBookingView::make($b))->values(),
            // Phase 19: an open "Is everything OK?" check, and unread chat per passenger.
            'safety' => [
                'ride_check' => app(TripSafetyService::class)->openCheckFor($trip, $request->user())?->toApi($request->user()),
                'unread_messages' => TripMessage::whereIn('booking_id', $trip->bookings->pluck('id'))->where('sender_role', 'PASSENGER')->whereNull('read_at')
                    ->selectRaw('booking_id, COUNT(*) AS n')->groupBy('booking_id')->pluck('n', 'booking_id')->map(fn ($n) => (int) $n),
            ],
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $trips = Trip::where('driver_id', $request->user()->id)
            ->with(['bookings.passenger:id,full_name', 'bookings.errand', 'bookings.payments', 'commissionRecord'])
            ->latest()->paginate(min(50, max(1, (int) $request->query('per_page', 20))));

        return response()->json([
            'data' => $trips->getCollection()->map(fn (Trip $t) => [
                'id' => $t->id,
                'trip_type' => $t->trip_type,
                'status' => $t->status,
                'started_at' => $t->started_at?->toIso8601String(),
                'completed_at' => $t->completed_at?->toIso8601String(),
                'commission' => $t->commissionRecord ? (float) $t->commissionRecord->commission_amount : null,
                'bookings' => $t->bookings->map(fn ($b) => DriverBookingView::make($b))->values(),
            ])->values(),
            'meta' => ['current_page' => $trips->currentPage(), 'last_page' => $trips->lastPage(), 'total' => $trips->total()],
        ]);
    }
}
