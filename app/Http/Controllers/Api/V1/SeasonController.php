<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\SeasonService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 44, GET /app/season?town=: the seasonal looks for now and the coming weeks. */
class SeasonController extends Controller
{
    public function __invoke(Request $request, SeasonService $seasons): JsonResponse
    {
        $data = $request->validate(['town' => ['nullable', 'string', 'max:100']]);

        return response()->json(['seasons' => $seasons->schedule($data['town'] ?? null)]);
    }
}
