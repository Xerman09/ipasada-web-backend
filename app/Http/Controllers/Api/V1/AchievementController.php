<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AchievementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 42: the Badges section in both apps. */
class AchievementController extends Controller
{
    public function __construct(private readonly AchievementService $achievements) {}

    /** GET /me/achievements */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->achievements->summary($request->user()));
    }

    /** POST /me/achievements/seen: new badges were shown, so they are not celebrated again. */
    public function seen(Request $request): JsonResponse
    {
        $this->achievements->markSeen($request->user());

        return response()->json(['message' => 'OK']);
    }
}
