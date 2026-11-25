<?php

namespace App\Http\Controllers\Web\Admin;

use App\Events\SosStatusChanged;
use App\Http\Controllers\Controller;
use App\Models\SosIncident;
use App\Services\ActivityLoggerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class LiveSosCommandCenterController extends Controller
{
    public function index(): View
    {
        return view('admin.sos.index', [
            'incidents' => $this->incidents(),
            'recent' => SosIncident::with('reporter:id,full_name')
                ->whereIn('status', ['RESOLVED', 'FALSE_ALARM'])
                ->latest('updated_at')->limit(10)->get(),
        ]);
    }

    public function feed(): JsonResponse
    {
        return response()->json(['incidents' => $this->incidents()]);
    }

    public function updateStatus(Request $request, SosIncident $incident, ActivityLoggerService $logger): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['RESPONDED', 'RESOLVED', 'FALSE_ALARM'])]]);

        $old = $incident->status;
        $incident->update([
            'status' => $data['status'],
            'resolved_at' => in_array($data['status'], ['RESOLVED', 'FALSE_ALARM'], true) ? now() : null,
        ]);

        $logger->log('sos_status_changed', $incident, ['status' => $old], ['status' => $data['status']]);
        SosStatusChanged::safeDispatch($incident);

        $label = ['RESPONDED' => 'marked as responding', 'RESOLVED' => 'resolved', 'FALSE_ALARM' => 'closed as a false alarm'][$data['status']];

        return back()->with('status', "SOS alert {$label}.");
    }

    private function incidents(): array
    {
        return SosIncident::with(['reporter:id,full_name,role', 'trip:id,toda_id', 'trip.toda:id,code'])
            ->whereIn('status', ['TRIGGERED', 'RESPONDED'])
            ->latest()
            ->get()
            ->map(fn (SosIncident $s) => [
                'id' => $s->id,
                'status' => $s->status,
                'reporter' => $s->reporter?->full_name ?? 'Unknown',
                'reporter_role' => $s->reporter?->role?->value,
                'toda' => $s->trip?->toda?->code,
                'lat' => $s->location?->latitude,
                'lng' => $s->location?->longitude,
                'age' => $s->created_at->diffForHumans(),
                'action' => route('admin.sos.status', $s),
            ])
            ->all();
    }
}
