<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PitakaTopup;
use App\Services\Payments\GatewayPaymentService;
use App\Services\PitakaService;
use App\Support\Payments\GatewayError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Phase 45.3 and 45.4: the passenger's Pitaka screen and top-ups. */
class PitakaController extends Controller
{
    public function __construct(private readonly PitakaService $pitaka) {}

    /** GET /passenger/pitaka: balance, what is held for rides, and the latest entries. */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->pitaka->summary($request->user()));
    }

    /**
     * POST /passenger/pitaka/topup {amount, method, no_cash_out}: opens a GCash / Maya checkout.
     * no_cash_out must be true: the app shows "can't be cashed out" before every top-up.
     */
    public function topup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer'],
            'method' => ['required', Rule::in(GatewayPaymentService::METHODS)],
            'no_cash_out' => ['accepted'],
        ], ['no_cash_out.accepted' => 'Confirm that Pitaka money can only pay for iPasada rides and cannot be cashed out.']);

        try {
            $result = $this->pitaka->startTopup($request->user(), (int) $data['amount'], $data['method']);
        } catch (GatewayError) {
            return response()->json(['message' => 'GCash and Maya are not answering right now. Try again later.', 'reason' => 'GATEWAY_UNAVAILABLE'], 503);
        }

        return response()->json([
            'message' => 'Complete the payment in '.($data['method'] === 'MAYA' ? 'Maya' : 'GCash').'. Your Pitaka is credited as soon as the payment is confirmed.',
            'topup' => $result['topup']->only(['id', 'amount', 'method', 'status']),
            'checkout_url' => $result['checkout_url'],
        ], 201);
    }

    /** GET /passenger/pitaka/topups/{topup}: whether a top-up was confirmed yet. */
    public function topupStatus(Request $request, PitakaTopup $topup): JsonResponse
    {
        abort_unless($topup->passenger_id === $request->user()->id, 404);

        return response()->json(['topup' => $topup->only(['id', 'amount', 'method', 'status', 'paid_at'])]);
    }
}
