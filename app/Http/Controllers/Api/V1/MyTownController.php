<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Town;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Phase 35.3: the town a passenger or driver is in, with its hotline, for the Safety and Help
 * screens. A driver's town is their TODA's. A passenger's is where they are now (when the app
 * sends a location), else their account's town, else the town of their last ride.
 */
class MyTownController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);

        $name = Town::ofUser($request->user(), isset($data['latitude']) ? new Point((float) $data['latitude'], (float) $data['longitude'], 4326) : null);
        $town = $name ? Town::where('name', $name)->first(['name', 'status', 'hotline_phone', 'support_email']) : null;

        return response()->json(['town' => $town ? $town->only(['name', 'status', 'hotline_phone', 'support_email']) : null]);
    }
}
