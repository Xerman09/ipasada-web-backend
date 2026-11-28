<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\PassengerSavedPlace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * "Where to?" shortcuts on the passenger home screen, as in Grab: saved places (Home, Work,
 * others) and the last few drop-offs. Drop-offs only; the pickup is always the GPS position.
 */
class PassengerPlacesController extends Controller
{
    /** How many recent drop-offs to offer. */
    private const RECENT = 5;

    /** GET /passenger/places */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $saved = PassengerSavedPlace::where('user_id', $user->id)
            ->orderByRaw("FIELD(label, 'HOME', 'WORK', 'OTHER')")->orderBy('name')
            ->get()->map->toApi();

        // Most recent first, one entry per spot (about 20 m apart), skipping saved places.
        $recent = [];
        $seen = $saved->map(fn ($p) => self::spot($p['latitude'], $p['longitude']))->all();
        Booking::where('passenger_id', $user->id)->whereIn('status', ['COMPLETED', 'ACCEPTED', 'PENDING'])
            ->latest()->limit(40)->get(['id', 'dropoff_location', 'dropoff_address', 'created_at'])
            ->each(function (Booking $b) use (&$recent, &$seen) {
                $key = self::spot($b->dropoff_location->latitude, $b->dropoff_location->longitude);
                if (count($recent) >= self::RECENT || in_array($key, $seen, true)) {
                    return;
                }
                $seen[] = $key;
                $recent[] = [
                    'name' => $b->dropoff_address,
                    'latitude' => $b->dropoff_location->latitude,
                    'longitude' => $b->dropoff_location->longitude,
                    'used_at' => $b->created_at->toIso8601String(),
                ];
            });

        return response()->json(['saved' => $saved->values(), 'recent' => $recent]);
    }

    /** POST /passenger/places {label, name, latitude, longitude}. Home and Work replace the old one. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', Rule::in(PassengerSavedPlace::LABELS)],
            'name' => ['required', 'string', 'max:80'],
            'latitude' => ['required', 'numeric', 'between:4,22'],
            'longitude' => ['required', 'numeric', 'between:116,127'],
        ], [
            'latitude.between' => 'That place is outside the Philippines.',
            'longitude.between' => 'That place is outside the Philippines.',
        ]);
        $userId = $request->user()->id;
        $data['name'] = trim(preg_replace('/\s+/u', ' ', $data['name']));

        if ($data['label'] === 'OTHER') {
            abort_if(
                PassengerSavedPlace::where('user_id', $userId)->where('label', 'OTHER')->count() >= PassengerSavedPlace::MAX_OTHER,
                422,
                'You can save up to '.PassengerSavedPlace::MAX_OTHER.' other places. Remove one first.',
            );
            $place = PassengerSavedPlace::create(['user_id' => $userId, ...$data]);
        } else {
            $place = PassengerSavedPlace::updateOrCreate(['user_id' => $userId, 'label' => $data['label']], $data);
        }

        return response()->json($place->toApi(), 201);
    }

    /** DELETE /passenger/places/{place} */
    public function destroy(Request $request, PassengerSavedPlace $place): JsonResponse
    {
        abort_unless($place->user_id === $request->user()->id, 404, 'Place not found.');
        $place->delete();

        return response()->json(['message' => 'Place removed.']);
    }

    /** Rounds to about 20 m so taps a few metres apart count as the same spot. */
    private static function spot(float $lat, float $lng): string
    {
        return round($lat, 4).','.round($lng, 4);
    }
}
