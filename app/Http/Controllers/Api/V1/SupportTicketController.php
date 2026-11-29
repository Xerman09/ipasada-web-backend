<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\SupportTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Help center → "Contact support" and "Report a problem with a ride" in the passenger app.
 * Staff answer in the portal (Admin\SupportTicketController).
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
            abort_unless(Booking::where('id', $data['booking_id'])->where('passenger_id', $user->id)->exists(), 422, 'That ride isn’t one of yours.');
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

        return response()->json(['message' => 'Thanks. iPasada support will reply here.', 'ticket' => $ticket->toApi()], 201);
    }
}
