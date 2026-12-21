<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PitakaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 45.3: the passenger's Pitaka screen. */
class PitakaController extends Controller
{
    public function __construct(private readonly PitakaService $pitaka) {}

    /** GET /passenger/pitaka: balance, what is held for rides, and the latest entries. */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->pitaka->summary($request->user()));
    }
}
