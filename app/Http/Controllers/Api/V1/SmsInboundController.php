<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AssistedBookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/v1/sms/inbound (Phase 21, book by text). The SMS provider forwards each text sent to
 * the iPasada number or shortcode here with the shared secret in the X-Webhook-Secret header.
 * A ?secret= in the URL is refused: query strings land in server and proxy logs. Switched off
 * (404) until SMS_INBOUND_SECRET is set. Accepts the common field names for the sender (from,
 * number, sender, mobile) and the text (message, text, body).
 */
class SmsInboundController extends Controller
{
    public function __invoke(Request $request, AssistedBookingService $bookings): JsonResponse
    {
        $secret = (string) config('services.sms_inbound.secret');
        abort_if($secret === '', 404);
        abort_unless(hash_equals($secret, (string) $request->header('X-Webhook-Secret', '')), 403);

        $from = (string) ($request->input('from') ?? $request->input('number') ?? $request->input('sender') ?? $request->input('mobile') ?? '');
        $text = mb_substr((string) ($request->input('message') ?? $request->input('text') ?? $request->input('body') ?? ''), 0, 320);

        return response()->json(['reply' => $bookings->handleText($from, $text)]);
    }
}
