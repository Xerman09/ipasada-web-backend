<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\RoadRestriction;
use App\Models\Terminal;
use App\Models\Town;
use App\Services\RoadRestrictionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Phase 35.3: the town a passenger or driver is in, with its hotline, for the Safety and Help
 * screens. A driver's town is their TODA's. A passenger's is where they are now (when the app
 * sends a location), else their account's town, else the town of their last ride.
 *
 * Phase 40.2: area is the box around the town's terminals, with a margin, so the passenger app
 * can save the town's map for when there is no signal. Null while the town has no terminals.
 *
 * Phase 36.1: restrictions are the town's roads in force where tricycles may not stop, drawn on
 * the passenger's booking map and the driver's map, with the reason on tap.
 */
class MyTownController extends Controller
{
    /** About 3 km around the outermost terminals. */
    public const AREA_MARGIN = 0.03;

    /** A box no bigger than about 30 km a side, so a stray terminal cannot make a huge download. */
    public const AREA_MAX_SPAN = 0.3;

    public function __invoke(Request $request, RoadRestrictionService $restrictions): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);

        $name = Town::ofUser($request->user(), isset($data['latitude']) ? new Point((float) $data['latitude'], (float) $data['longitude'], 4326) : null);
        $town = $name ? Town::where('name', $name)->first(['name', 'status', 'hotline_phone', 'support_email']) : null;

        return response()->json(['town' => $town ? [
            ...$town->only(['name', 'status', 'hotline_phone', 'support_email']),
            'area' => $this->area($town),
            'restrictions' => $restrictions->forTown($town->name, true)->map(fn (RoadRestriction $r) => $r->toMap())->values(),
        ] : null]);
    }

    /** @return array{south: float, west: float, north: float, east: float}|null */
    private function area(Town $town): ?array
    {
        $points = Terminal::query()->whereIn('toda_id', $town->todas()->select('id'))->whereNotNull('location')->get(['location'])
            ->map(fn (Terminal $t) => $t->location)->filter();
        if ($points->isEmpty()) {
            return null;
        }

        $lat = $points->map(fn (Point $p) => $p->latitude);
        $lng = $points->map(fn (Point $p) => $p->longitude);
        $box = ['south' => $lat->min() - self::AREA_MARGIN, 'west' => $lng->min() - self::AREA_MARGIN, 'north' => $lat->max() + self::AREA_MARGIN, 'east' => $lng->max() + self::AREA_MARGIN];
        // Too wide: keep a box of the largest size around the middle.
        foreach ([['south', 'north'], ['west', 'east']] as [$low, $high]) {
            if ($box[$high] - $box[$low] > self::AREA_MAX_SPAN) {
                $mid = ($box[$high] + $box[$low]) / 2;
                [$box[$low], $box[$high]] = [$mid - self::AREA_MAX_SPAN / 2, $mid + self::AREA_MAX_SPAN / 2];
            }
        }

        return array_map(fn (float $v) => round($v, 5), $box);
    }
}
