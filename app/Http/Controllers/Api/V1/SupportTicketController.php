<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\SupportTicket;
use App\Services\LostItemService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Help center → "Contact support" and "Report a problem with a ride" in the passenger and rider
 * apps. Staff answer in the portal (Admin\SupportTicketController).
 */
class SupportTicketController extends Controller
{
    /** GET /me/support-tickets: the passenger's own requests, newest first. */
    public function index(Request $request): JsonResponse
    {
        return response()->json(
            SupportTicket::where('user_id', $request->user()->id)->latest()->limit(50)->get()->map->toApi()->values(),
        );
    }

    /** POST /me/support-tickets {category, message, booking_id?} */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'category' => ['required', Rule::in(SupportTicket::CATEGORIES)],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
            'booking_id' => ['nullable', 'uuid'],
        ], ['message.min' => 'Tell us a little more (at least 10 characters).']);

        if (filled($data['booking_id'] ?? null)) {
            // A passenger's own booking, or a booking on one of the driver's trips.
            $mine = Booking::where('id', $data['booking_id'])
                ->where(fn ($q) => $q->where('passenger_id', $user->id)->orWhereHas('trip', fn ($t) => $t->where('driver_id', $user->id)))
                ->exists();
            abort_unless($mine, 422, 'That ride isn’t one of yours.');
        }
        abort_if(
            SupportTicket::where('user_id', $user->id)->where('status', '!=', 'RESOLVED')->count() >= SupportTicket::MAX_OPEN,
            422,
            'You already have '.SupportTicket::MAX_OPEN.' open requests. We’ll answer those first.',
        );

        $ticket = SupportTicket::create([
            'user_id' => $user->id,
            'booking_id' => $data['booking_id'] ?? null,
            'category' => $data['category'],
            'message' => trim($data['message']),
            'status' => 'OPEN',
        ]);
        app(LostItemService::class)->fromTicket($ticket);

        return response()->json(['message' => 'Thanks. iPasada support will reply here.', 'ticket' => $ticket->toApi()], 201);
    }
}
