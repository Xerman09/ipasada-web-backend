<?php

namespace App\Http\Controllers\Web\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Toda;
use App\Models\User;
use App\Services\ActivityLoggerService;
use App\Services\TodaAreaService;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;

class TodaManagementController extends Controller
{
    public function __construct(private ActivityLoggerService $logger, private TodaAreaService $areas) {}

    public function index(Request $request): View
    {
        $todas = TownScope::whereTown(Toda::query(), $request->user())->with('president:id,full_name,phone_number')
            ->withCount(['terminals', 'memberships' => fn ($q) => $q->where('is_active', true)->whereNotNull('approved_at')])
            ->orderBy('name')
            ->get();

        // TODA areas decide who serves a pickup, so mistakes in them are shown here.
        $areaProblems = $this->areas->problems(TownScope::limited($request->user()) ? $todas->pluck('id') : null);

        return view('admin.todas.index', compact('todas', 'areaProblems'));
    }

    public function create(): View
    {
        return view('admin.todas.form', ['toda' => new Toda, 'presidents' => $this->presidents(), 'points' => []]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $toda = DB::transaction(function () use ($data) {
            $toda = Toda::create($data['attributes']);
            $this->assignPresident($toda, $data['attributes']['president_user_id']);

            return $toda;
        });

        $this->logger->log('toda_created', $toda, null, ['code' => $toda->code, 'name' => $toda->name]);

        return redirect()->route('admin.todas.index')->with('status', "{$toda->name} was created.");
    }

    public function edit(Toda $toda): View
    {
        $points = collect($toda->boundary_polygon?->getGeometries()[0]?->getGeometries() ?? [])
            ->map(fn (Point $p) => [$p->latitude, $p->longitude])
            ->slice(0, -1) // drop the closing vertex
            ->values()
            ->all();

        return view('admin.todas.form', ['toda' => $toda, 'presidents' => $this->presidents($toda), 'points' => $points]);
    }

    public function update(Request $request, Toda $toda): RedirectResponse
    {
        $data = $this->validated($request, $toda);
        $old = $toda->only(['name', 'code', 'lgu_municipality', 'president_user_id', 'neighbors_can_help']);

        DB::transaction(function () use ($toda, $data) {
            if ($toda->president_user_id && $toda->president_user_id !== $data['attributes']['president_user_id']) {
                User::whereKey($toda->president_user_id)->update(['toda_id' => null]);
            }
            $toda->update($data['attributes']);
            $this->assignPresident($toda, $data['attributes']['president_user_id']);
        });

        $this->logger->log('toda_updated', $toda, $old, $toda->only(array_keys($old)));

        return redirect()->route('admin.todas.index')->with('status', "{$toda->name} was updated.");
    }

    public function destroy(Toda $toda): RedirectResponse
    {
        if ($toda->terminals()->exists()) {
            return back()->withErrors(['toda' => "Remove the terminals of {$toda->name} before deleting it."]);
        }

        $toda->delete();
        $this->logger->log('toda_deleted', $toda);

        return redirect()->route('admin.todas.index')->with('status', "{$toda->name} was removed.");
    }

    private function validated(Request $request, ?Toda $toda = null): array
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['required', 'string', 'max:20', 'alpha_dash', Rule::unique('todas', 'code')->ignore($toda?->id)->where('is_delete', 0)],
            // An admin who covers every town may type a new town; one with towns assigned picks theirs.
            'lgu_municipality' => ['required', 'string', 'max:100', ...(TownScope::limited($request->user()) ? [Rule::in(TownScope::names($request->user())->all())] : [])],
            'accreditation_number' => ['nullable', 'string', 'max:60'],
            'accreditation_valid_until' => ['nullable', 'date_format:Y-m-d'],
            'president_user_id' => ['nullable', 'uuid', Rule::exists('users', 'id')->where('role', UserRole::TODA_PRESIDENT->value)->where('is_delete', 0)],
            'boundary' => ['required', 'json'],
            'neighbors_can_help' => ['nullable', 'boolean'],
        ]);

        $points = json_decode($input['boundary'], true);
        if (! is_array($points) || count($points) < 3) {
            throw ValidationException::withMessages(['boundary' => 'Click at least three points on the map to draw the TODA boundary.']);
        }

        $ring = array_map(fn ($p) => new Point((float) $p[0], (float) $p[1], 4326), $points);
        $ring[] = $ring[0]; // close the ring

        return ['attributes' => [
            'name' => $input['name'],
            'code' => strtoupper($input['code']),
            'lgu_municipality' => $input['lgu_municipality'],
            'accreditation_number' => $input['accreditation_number'] ?? null,
            'accreditation_valid_until' => $input['accreditation_valid_until'] ?? null,
            'president_user_id' => $input['president_user_id'] ?? null,
            'boundary_polygon' => new Polygon([new LineString($ring, 4326)], 4326),
            'neighbors_can_help' => $request->boolean('neighbors_can_help'),
        ]];
    }

    private function assignPresident(Toda $toda, ?string $userId): void
    {
        if ($userId) {
            // One TODA per president: detach them from any previous TODA first.
            Toda::where('president_user_id', $userId)->whereKeyNot($toda->id)->update(['president_user_id' => null]);
            User::whereKey($userId)->update(['toda_id' => $toda->id]);
        }
    }

    private function presidents(?Toda $toda = null)
    {
        return User::where('role', UserRole::TODA_PRESIDENT)
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'phone_number', 'toda_id']);
    }
}
