<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\SosIncident;
use App\Models\TerminalQueue;
use App\Models\Trip;
use App\Services\QueueBoardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(private QueueBoardService $board) {}

    /** TODA presidents are always scoped to their own TODA; admins see everything. */
    private function scopeToda(Request $request): ?string
    {
        $user = $request->user();
        if ($user->hasRole('TODA_PRESIDENT')) {
            abort_unless($user->toda_id, 403, 'Your account is not assigned to a TODA yet. Ask an administrator to attach you.');

            return $user->toda_id;
        }

        return null;
    }

    public function index(Request $request): View|RedirectResponse
    {
        // Phase 25: a town official starts on the town overview.
        if ($request->user()->hasRole('LGU')) {
            return redirect()->route('lgu.overview');
        }
        $todaId = $this->scopeToda($request);

        $activeQueue = TerminalQueue::whereIn('status', ['WAITING', 'OFFERED'])
            ->when($todaId, fn ($q) => $q->whereHas('terminal', fn ($t) => $t->where('toda_id', $todaId)))
            ->count();

        $completedToday = Trip::where('status', 'COMPLETED')
            ->whereDate('completed_at', today())
            ->when($todaId, fn ($q) => $q->where('toda_id', $todaId))
            ->count();

        $pending = $this->pendingVetting($todaId);

        $sos = SosIncident::with('reporter:id,full_name')
            ->whereIn('status', ['TRIGGERED', 'RESPONDED'])
            ->when($todaId, fn ($q) => $q->whereHas('trip', fn ($t) => $t->where('toda_id', $todaId)))
            ->latest()
            ->get();

        $terminals = $this->board->terminalsForMap($todaId);

        return view('dashboard', [
            'kpis' => [
                ['label' => 'Active queue', 'value' => $activeQueue, 'icon' => 'ph-queue', 'tone' => 'amber', 'hint' => 'Drivers waiting or offered'],
                ['label' => 'Completed trips today', 'value' => $completedToday, 'icon' => 'ph-flag-checkered', 'tone' => 'emerald', 'hint' => today()->format('M j, Y')],
                ['label' => 'Pending vetting', 'value' => $pending->count(), 'icon' => 'ph-identification-card', 'tone' => 'sky', 'hint' => $todaId ? 'Awaiting your endorsement' : 'Submitted or endorsed'],
                ['label' => 'Active SOS', 'value' => $sos->count(), 'icon' => 'ph-siren', 'tone' => 'crimson', 'hint' => 'Triggered or responding'],
            ],
            'rows' => $this->board->rows($todaId),
            'terminals' => $terminals,
            'sos' => $sos->map(fn ($s) => [
                'id' => $s->id, 'status' => $s->status, 'reporter' => $s->reporter?->full_name,
                'lat' => $s->location?->latitude, 'lng' => $s->location?->longitude,
            ])->values(),
            'pending' => $pending->take(6),
            'isPresident' => (bool) $todaId,
        ]);
    }

    public function queue(Request $request): JsonResponse
    {
        abort_if($request->user()->hasRole('LGU'), 403);

        return response()->json(['rows' => $this->board->rows($this->scopeToda($request))]);
    }

    /**
     * @return Collection<int, array{name: string, status: string, url: string, submitted: string}>
     */
    private function pendingVetting(?string $todaId)
    {
        if ($todaId) {
            return DriverTodaMembership::with('driver:id,full_name')
                ->where('toda_id', $todaId)
                ->whereNull('endorsed_at')
                ->whereHas('driver.driverProfile', fn ($q) => $q->where('verification_status', 'SUBMITTED'))
                ->latest()
                ->get()
                ->map(fn ($m) => [
                    'name' => $m->driver?->full_name ?? 'Unnamed driver',
                    'status' => 'SUBMITTED',
                    'url' => route('toda.vetting.index'),
                    'submitted' => $m->created_at->diffForHumans(),
                ]);
        }

        return DriverProfile::with('user:id,full_name')
            ->whereIn('verification_status', ['SUBMITTED', 'ENDORSED_BY_TODA'])
            ->latest('updated_at')
            ->get()
            ->map(fn ($p) => [
                'name' => $p->user?->full_name ?? 'Unnamed driver',
                'status' => $p->verification_status,
                'url' => route('admin.drivers.show', $p),
                'submitted' => $p->updated_at->diffForHumans(),
            ]);
    }
}
