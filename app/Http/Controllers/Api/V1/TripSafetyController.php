<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\RideCheck;
use App\Models\TripMessage;
use App\Services\TripSafetyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MatanYadaev\EloquentSpatial\Objects\Point;

/** Phase 19 in both apps: answering a ride check, and the chat between passenger and driver. */
class TripSafetyController extends Controller
{
    public function __construct(private readonly TripSafetyService $safety) {}

    /** POST /ride-checks/{check}/answer {answer: OK|HELP, latitude?, longitude?} */
    public function answer(Request $request, RideCheck $check): JsonResponse
    {
        $data = $request->validate([
            'answer' => ['required', 'in:OK,HELP'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);
        $where = isset($data['latitude'], $data['longitude']) ? new Point((float) $data['latitude'], (float) $data['longitude'], 4326) : null;
        $check = $this->safety->answer($check, $request->user(), $data['answer'], $where);

        return response()->json([
            'message' => $data['answer'] === 'HELP' ? 'Help is on the way. The SOS team and your emergency contacts were alerted.' : 'Thanks. Have a safe ride.',
            'ride_check' => $check->toApi($request->user()),
        ]);
    }

    /** GET /bookings/{booking}/messages: the chat, oldest first; marks the other side's messages read. */
    public function messages(Request $request, Booking $booking): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->safety->roleIn($booking, $user), 404, 'Booking not found.');

        TripMessage::where('booking_id', $booking->id)->where('sender_id', '!=', $user->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json([
            'can_send' => (bool) $booking->trip_id && $this->safety->canChat($booking),
            'data' => TripMessage::where('booking_id', $booking->id)->orderBy('created_at')->limit(200)->get()->map->toApi($user)->values(),
        ]);
    }

    /** POST /bookings/{booking}/messages {body} */
    public function send(Request $request, Booking $booking): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:300']]);
        abort_if(trim($data['body']) === '', 422, 'Type a message.');
        $message = $this->safety->sendMessage($booking, $request->user(), $data['body']);

        return response()->json(['message' => $message->toApi($request->user())], 201);
    }
}
