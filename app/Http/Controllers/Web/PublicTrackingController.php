<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\TripLocationTrack;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * GET /track/{share_token}: read-only live trip view for a passenger's shared link.
 * Shows no phone numbers and only the driver's first name and body number (RA 10173).
 */
class PublicTrackingController extends Controller
{
    public function show(string $shareToken): View
    {
        return view('track.show', ['data' => $this->payload($this->booking($shareToken)), 'token' => $shareToken]);
    }

    public function status(string $shareToken): JsonResponse
    {
        return response()->json($this->payload($this->booking($shareToken)));
    }

    private function booking(string $shareToken): Booking
    {
        abort_unless(strlen($shareToken) === 64, 404);

        return Booking::with(['trip.driver:id,full_name', 'trip.vehicle:id,plate_number', 'trip.toda:id,name,code'])
            ->where('share_token', $shareToken)
            ->firstOrFail();
    }

    private function payload(Booking $booking): array
    {
        $trip = $booking->trip;
        $last = $trip
            ? TripLocationTrack::where('trip_id', $trip->id)->latest('recorded_at')->first()
            : null;

        $live = in_array($booking->status, ['ACCEPTED', 'BOARDED'], true);

        $membership = $trip?->driver?->todaMemberships()->where('toda_id', $trip->toda_id)->where('is_active', true)->first();

        return [
            'status' => $booking->status,
            'trip_status' => $trip?->status,
            'trip_type' => $booking->trip_type,
            'pickup' => ['lat' => $booking->pickup_location->latitude, 'lng' => $booking->pickup_location->longitude, 'address' => $booking->pickup_address],
            'dropoff' => ['lat' => $booking->dropoff_location->latitude, 'lng' => $booking->dropoff_location->longitude, 'address' => $booking->dropoff_address],
            'driver_first_name' => $trip?->driver?->full_name ? Str::before($trip->driver->full_name, ' ') : null,
            'body_number' => $membership?->body_number,
            'plate_number' => $trip?->vehicle?->plate_number,
            'toda' => $trip?->toda?->name,
            'driver_location' => ($live && $last) ? ['lat' => $last->location->latitude, 'lng' => $last->location->longitude] : null,
            'last_update' => $last?->recorded_at?->diffForHumans(),
        ];
    }
}
