<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\DispatchOfferSent;
use App\Http\Controllers\Controller;
use App\Models\DispatchLog;
use App\Services\DispatchService;
use App\Services\SmsOfferService;
use App\Support\Assistance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Driver response to a ride offer: accept (Task 6.1) or decline (Task 6.2). */
class DriverOfferController extends Controller
{
    public function __construct(private readonly DispatchService $dispatch) {}

    /**
     * GET /driver/offers/current: the open offer, if any, with the seconds left. The app also
     * gets offers over Reverb; this covers a missed event or an app restart (Task 9.5).
     */
    public function current(Request $request): JsonResponse
    {
        $offer = DispatchLog::with('booking')->where('driver_id', $request->user()->id)->whereNull('outcome')
            ->latest('offered_at')->first();

        if (! $offer || $offer->booking?->status !== 'PENDING' || $this->dispatch->offerHasExpired($offer)) {
            return response()->json(['offer' => null]);
        }

        $left = max(0, SmsOfferService::secondsToAnswer($offer) - (int) $offer->offered_at->diffInSeconds(now(), true));

        return response()->json(['offer' => ['expires_in' => $left] + (new DispatchOfferSent($offer))->broadcastWith()]);
    }

    /** POST /driver/offers/{offer}/decline: the driver goes to the back of the line and the next driver is offered the ride. */
    public function decline(Request $request, DispatchLog $offer): JsonResponse
    {
        abort_unless($offer->driver_id === $request->user()->id, 404, 'This ride offer is not yours.');

        $this->dispatch->declineOffer($request->user(), $offer);

        return response()->json(['message' => 'Offer declined. You are now at the back of the queue.']);
    }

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
                'has_baggage' => (bool) $booking->has_baggage,
                'assistance' => Assistance::forDriver($booking->assistance),
                'pickup_note' => $booking->pickup_note,
                'errand' => $booking->errand?->toApi($booking),
            ],
        ]);
    }
}
