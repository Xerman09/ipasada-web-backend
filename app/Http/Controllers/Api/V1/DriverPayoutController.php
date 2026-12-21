<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DriverPayoutLine;
use App\Services\DriverPayoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 45.8: the driver's weekly cash payouts, and confirming that the cash was received. */
class DriverPayoutController extends Controller
{
    public function __construct(private readonly DriverPayoutService $payouts) {}

    /** GET /driver/payouts */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->payouts->summary($request->user()));
    }

    /** POST /driver/payouts/{line}/confirm */
    public function confirm(Request $request, DriverPayoutLine $line): JsonResponse
    {
        return $this->answer($request, $line, true);
    }

    /** POST /driver/payouts/{line}/dispute {note} */
    public function dispute(Request $request, DriverPayoutLine $line): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']]);

        return $this->answer($request, $line, false, $data['note']);
    }

    private function answer(Request $request, DriverPayoutLine $line, bool $received, ?string $note = null): JsonResponse
    {
        abort_unless($line->driver_id === $request->user()->id, 404);
        try {
            $line = $this->payouts->answer($line, $received, $note);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['status' => $line->status]);
    }
}
