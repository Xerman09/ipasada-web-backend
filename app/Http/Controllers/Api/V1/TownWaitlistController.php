<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Town;
use App\Models\TownWaitlist;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 35.2: "Tell me when it opens" for a town that is being set up or paused. */
class TownWaitlistController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['town' => ['required', 'string', 'max:100']]);
        $town = Town::where('name', $data['town'])->first();

        if (! $town) {
            return response()->json(['message' => 'We could not find that town.'], 404);
        }
        if ($town->isActive()) {
            return response()->json(['message' => "iPasada is already open in {$town->name}.", 'reason' => 'TOWN_OPEN'], 422);
        }

        // Asking again after being told (a town paused and reopened) puts them back on the list.
        TownWaitlist::updateOrCreate(['town_id' => $town->id, 'user_id' => $request->user()->id], ['notified_at' => null]);

        return response()->json(['waiting' => true, 'town' => $town->name], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['town' => ['required', 'string', 'max:100']]);
        $town = Town::where('name', $data['town'])->first();
        if ($town) {
            TownWaitlist::where('town_id', $town->id)->where('user_id', $request->user()->id)->delete();
        }

        return response()->json(['waiting' => false]);
    }

    /** Whether this passenger is waiting for the town. */
    public static function isWaiting(Town $town, string $userId): bool
    {
        return TownWaitlist::where('town_id', $town->id)->where('user_id', $userId)->whereNull('notified_at')->exists();
    }
}
