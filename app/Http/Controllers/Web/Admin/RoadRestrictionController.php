<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\RoadRestriction;
use App\Models\Town;
use App\Services\ActivityLoggerService;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;

/**
 * Phase 25: roads and areas where the town does not allow tricycles to pick up or drop off,
 * drawn on the map. Bookings and fare estimates with a pin inside one in force are refused.
 */
class RoadRestrictionController extends Controller
{
    public function __construct(private ActivityLoggerService $logger) {}

    public function index(Request $request): View
    {
        return view('admin.restrictions.index', [
            'restrictions' => TownScope::whereTown(RoadRestriction::query(), $request->user())->orderBy('lgu_municipality')->latest()->get(),
        ]);
    }

    public function create(): View
    {
        return $this->form(new RoadRestriction(['is_active' => true]));
    }

    public function store(Request $request): RedirectResponse
    {
        $restriction = RoadRestriction::create([...$this->validated($request), 'created_by' => $request->user()->id]);
        $this->logger->log('road_restriction_created', $restriction, null, $restriction->only(['name', 'lgu_municipality', 'starts_at', 'ends_at']));

        return redirect()->route('admin.restrictions.index')->with('status', "{$restriction->name} is saved. Pickups and drop-offs there are refused while it is in force.");
    }

    public function edit(RoadRestriction $restriction): View
    {
        return $this->form($restriction);
    }

    public function update(Request $request, RoadRestriction $restriction): RedirectResponse
    {
        $old = $restriction->only(['name', 'lgu_municipality', 'starts_at', 'ends_at', 'is_active']);
        $restriction->update($this->validated($request));
        $this->logger->log('road_restriction_updated', $restriction, $old, $restriction->only(array_keys($old)));

        return redirect()->route('admin.restrictions.index')->with('status', "{$restriction->name} was updated.");
    }

    public function destroy(RoadRestriction $restriction): RedirectResponse
    {
        $restriction->delete();
        $this->logger->log('road_restriction_removed', $restriction);

        return redirect()->route('admin.restrictions.index')->with('status', "{$restriction->name} was removed.");
    }

    private function form(RoadRestriction $restriction): View
    {
        return view('admin.restrictions.form', [
            'restriction' => $restriction,
            'points' => $restriction->exists ? $restriction->points() : [],
            'towns' => TownScope::names(request()->user()),
            // The others, drawn faintly so a new one is placed in context.
            'others' => TownScope::whereTown(RoadRestriction::query(), request()->user())->whereKeyNot($restriction->id)->get()->map->toMap()->values(),
        ]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'lgu_municipality' => ['required', 'string', Rule::in(TownScope::names($request->user())->all())],
            'name' => ['required', 'string', 'max:150'],
            'reason' => ['nullable', 'string', 'max:500'],
            'ordinance_number' => ['nullable', 'string', 'max:60'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'area' => ['required', 'json'],
        ], ['ends_at.after' => 'The end must be after the start.'], ['lgu_municipality' => 'town']);

        $points = json_decode($data['area'], true);
        if (! is_array($points) || count($points) < 3) {
            throw ValidationException::withMessages(['area' => 'Click at least three points on the map around the road or area.']);
        }
        $ring = array_map(fn ($p) => new Point((float) $p[0], (float) $p[1], 4326), $points);
        $ring[] = $ring[0];

        return [
            'lgu_municipality' => $data['lgu_municipality'],
            'name' => $data['name'],
            'reason' => $data['reason'] ?? null,
            'ordinance_number' => $data['ordinance_number'] ?? null,
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => $data['ends_at'] ?? null,
            'is_active' => $request->boolean('is_active'),
            'area' => new Polygon([new LineString($ring, 4326)], 4326),
        ];
    }
}
