<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Terminal;
use App\Models\Toda;
use App\Services\ActivityLoggerService;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MatanYadaev\EloquentSpatial\Objects\Point;

class TerminalGeofenceController extends Controller
{
    public function __construct(private ActivityLoggerService $logger) {}

    public function index(Request $request): View
    {
        $terminals = TownScope::whereToda(Terminal::query(), $request->user())->with('toda:id,name,code')
            ->withCount(['queues' => fn ($q) => $q->whereIn('status', ['WAITING', 'OFFERED'])])
            ->when($request->query('toda'), fn ($q, $id) => $q->where('toda_id', $id))
            ->orderBy('name')
            ->get();

        return view('admin.terminals.index', [
            'terminals' => $terminals,
            'todas' => TownScope::whereTown(Toda::query(), $request->user())->orderBy('name')->get(['id', 'name', 'code']),
            'selectedToda' => $request->query('toda'),
        ]);
    }

    public function create(Request $request): View
    {
        return view('admin.terminals.form', [
            'terminal' => new Terminal(['geofence_radius_meters' => 50, 'is_active' => true, 'toda_id' => $request->query('toda')]),
            'todas' => $this->todas(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $terminal = Terminal::create($this->validated($request));
        $this->logger->log('terminal_created', $terminal, null, $terminal->only(['name', 'toda_id', 'geofence_radius_meters']));

        return redirect()->route('admin.terminals.index')->with('status', "{$terminal->name} was created.");
    }

    public function edit(Terminal $terminal): View
    {
        return view('admin.terminals.form', ['terminal' => $terminal, 'todas' => $this->todas()]);
    }

    public function update(Request $request, Terminal $terminal): RedirectResponse
    {
        $old = $terminal->only(['name', 'toda_id', 'geofence_radius_meters', 'is_active']);
        $terminal->update($this->validated($request));
        $this->logger->log('terminal_updated', $terminal, $old, $terminal->only(array_keys($old)));

        return redirect()->route('admin.terminals.index')->with('status', "{$terminal->name} was updated.");
    }

    public function destroy(Terminal $terminal): RedirectResponse
    {
        if ($terminal->queues()->whereIn('status', ['WAITING', 'OFFERED'])->exists()) {
            return back()->withErrors(['terminal' => "{$terminal->name} still has drivers in queue. Clear the queue first."]);
        }

        $terminal->delete();
        $this->logger->log('terminal_deleted', $terminal);

        return redirect()->route('admin.terminals.index')->with('status', "{$terminal->name} was removed.");
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'toda_id' => ['required', 'uuid', 'exists:todas,id', ...(TownScope::limited($request->user()) ? [Rule::in(TownScope::todaIds($request->user())->all())] : [])],
            'name' => ['required', 'string', 'max:100'],
            'latitude' => ['required', 'numeric', 'between:4,22'],
            'longitude' => ['required', 'numeric', 'between:116,127'],
            'geofence_radius_meters' => ['required', 'integer', 'between:10,500'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'latitude.required' => 'Click the map to place the terminal centre.',
            'latitude.between' => 'The terminal must be inside the Philippines.',
            'longitude.between' => 'The terminal must be inside the Philippines.',
        ]);

        return [
            'toda_id' => $data['toda_id'],
            'name' => $data['name'],
            'location' => new Point((float) $data['latitude'], (float) $data['longitude'], 4326),
            'geofence_radius_meters' => $data['geofence_radius_meters'],
            'is_active' => $request->boolean('is_active'),
        ];
    }

    /** TODAs with their boundary as [[lat,lng],...] so the editor can draw it for context. */
    private function todas()
    {
        return TownScope::whereTown(Toda::query(), request()->user())->orderBy('name')->get()->map(fn (Toda $t) => [
            'id' => $t->id,
            'label' => "{$t->name} ({$t->code})",
            'boundary' => collect($t->boundary_polygon?->getGeometries()[0]?->getGeometries() ?? [])
                ->map(fn (Point $p) => [$p->latitude, $p->longitude])->values()->all(),
        ]);
    }
}
