<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Town;
use App\Models\User;
use App\Services\TodaAreaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Phase 35.3: the town a passenger or driver is in, with its hotline, for the Safety and Help
 * screens. A driver's town is their TODA's. A passenger's is where they are now (when the app
 * sends a location), else their account's town, else the town of their last ride.
 */
class MyTownController extends Controller
{
    public function __invoke(Request $request, TodaAreaService $areas): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);

        $name = self::townOf($request->user(), isset($data['latitude']) ? new Point((float) $data['latitude'], (float) $data['longitude'], 4326) : null, $areas);
        $town = $name ? Town::where('name', $name)->first(['name', 'status', 'hotline_phone', 'support_email']) : null;

        return response()->json(['town' => $town ? $town->only(['name', 'status', 'hotline_phone', 'support_email']) : null]);
    }

    public static function townOf(User $user, ?Point $at, TodaAreaService $areas): ?string
    {
        if ($user->hasRole(UserRole::DRIVER)) {
            return DB::table('driver_toda_memberships as m')->join('todas as t', 't.id', '=', 'm.toda_id')
                ->where('m.driver_id', $user->id)->where('m.is_active', true)->where('m.is_delete', false)
                ->value('t.lgu_municipality');
        }

        return ($at ? $areas->todaAt($at)?->lgu_municipality : null)
            ?? $user->lgu_municipality
            ?? DB::table('bookings as b')->join('todas as t', 't.id', '=', 'b.toda_id')
                ->where('b.passenger_id', $user->id)->orderByDesc('b.created_at')->value('t.lgu_municipality');
    }
}
