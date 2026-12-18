<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DemandHintService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 36.5: the rider app's "busy near ... now" card. */
class DriverDemandHintController extends Controller
{
    /** GET /driver/demand-hint: the busiest pickup spot in the driver's TODA at this hour, or null. */
    public function __invoke(Request $request, DemandHintService $demand): JsonResponse
    {
        return response()->json(['hint' => $demand->forDriver($request->user())]);
    }
}
