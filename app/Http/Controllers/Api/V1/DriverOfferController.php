<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DispatchLog;
use App\Services\DispatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Driver response to a ride offer (Task 6.1). Declines and timeouts are Task 6.2. */
class DriverOfferController extends Controller
{
    public function __construct(private readonly DispatchService $dispatch) {}

    /** POST /driver/offers/{offer}/accept */
    public function accept(Request $request, DispatchLog $offer): JsonResponse
    {
        abort_unless($offer->driver_id === $request->user()->id, 404, 'This ride offer is not yours.');

        $trip = $this->dispatch->acceptOffer($request->user(), $offer);
        $booking = $offer->booking->fresh();

        return response()->json([
            'message' => 'Ride accepted. Head to the pickup point.',
            'trip' => ['id' => $trip->id, 'status' => $trip->status, 'trip_type' => $trip->trip_type],
            'booking' => [
                'id' => $booking->id,
                'pickup' => ['latitude' => $booking->pickup_location->latitude, 'longitude' => $booking->pickup_location->longitude, 'address' => $booking->pickup_address],
                'dropoff' => ['latitude' => $booking->dropoff_location->latitude, 'longitude' => $booking->dropoff_location->longitude, 'address' => $booking->dropoff_address],
                'fare' => (float) $booking->calculated_fare,
            ],
        ]);
    }
}
