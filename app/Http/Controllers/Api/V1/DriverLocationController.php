<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DriverLocationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MatanYadaev\EloquentSpatial\Objects\Point;

/** POST /driver/location (Task 7.1): the Rider app sends a fix every few seconds while online. */
class DriverLocationController extends Controller
{
    public function __construct(private readonly DriverLocationService $locations) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'speed_kmh' => ['nullable', 'numeric', 'min:0'],
            'heading' => ['nullable', 'numeric', 'between:0,360'],
            'is_mock_gps' => ['required', 'boolean'],
        ]);

        $result = $this->locations->ingest(
            $request->user(),
            new Point((float) $data['latitude'], (float) $data['longitude'], 4326),
            isset($data['speed_kmh']) ? (float) $data['speed_kmh'] : null,
            isset($data['heading']) ? (float) $data['heading'] : null,
            $request->boolean('is_mock_gps'),
        );

        return response()->json(['message' => 'Location received.', ...$result]);
    }
}
