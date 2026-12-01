<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AdCampaign;
use App\Services\AdServingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Ads in the passenger app: one ad per spot, and batches of views, taps and hides. */
class AdController extends Controller
{
    public function __construct(private readonly AdServingService $ads) {}

    /** GET /ads?placement=RIDE_HOME&lat=..&lng=..: the ad for this spot, or null. */
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'placement' => ['required', Rule::in(array_keys(AdCampaign::PLACEMENTS))],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        [$ad, $area] = $this->ads->pick($request->user(), $data['placement'], isset($data['lat']) ? (float) $data['lat'] : null, isset($data['lng']) ? (float) $data['lng'] : null);

        return response()->json(['ad' => $ad ? $this->ads->toApi($ad, $data['placement'], $area) : null]);
    }

    /** POST /ads/events: up to 50 events from the app's queue. */
    public function events(Request $request): JsonResponse
    {
        $data = $request->validate([
            'events' => ['required', 'array', 'min:1', 'max:50'],
            'events.*.id' => ['required', 'string', 'max:64'],
            'events.*.campaign_id' => ['required', 'uuid'],
            'events.*.type' => ['required', Rule::in(AdServingService::EVENT_TYPES)],
            'events.*.placement' => ['required', Rule::in(array_keys(AdCampaign::PLACEMENTS))],
            'events.*.toda_id' => ['nullable', 'uuid'],
            'events.*.occurred_at' => ['required', 'date'],
        ]);

        return response()->json(['saved' => $this->ads->record($request->user(), $data['events'])]);
    }
}
