<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Trip;
use App\Support\DriverBookingView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /driver/trips: the driver's recent trips, with passengers anonymised after 24 hours (Task 7.3). */
class DriverTripHistoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $trips = Trip::where('driver_id', $request->user()->id)
            ->with(['bookings.passenger:id,full_name', 'commissionRecord'])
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
