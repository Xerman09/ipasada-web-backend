<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\IncentiveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 22: the rider app's bonus card and list. */
class DriverIncentiveController extends Controller
{
    /** GET /driver/incentives: goals and streaks with progress, boosts, and recent bonuses. */
    public function index(Request $request, IncentiveService $incentives): JsonResponse
    {
        return response()->json($incentives->progressFor($request->user()));
    }
}
