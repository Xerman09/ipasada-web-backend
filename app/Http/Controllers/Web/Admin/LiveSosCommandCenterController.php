<?php

namespace App\Http\Controllers\Web\Admin;

use App\Events\SosStatusChanged;
use App\Http\Controllers\Controller;
use App\Models\RideCheck;
use App\Models\SosIncident;
use App\Services\ActivityLoggerService;
use App\Support\TownScope;
use Illuminate\Database\Eloquent\Builder;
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
            'recent' => $this->inTowns(SosIncident::query())->with('reporter:id,full_name')
                ->whereIn('status', ['RESOLVED', 'FALSE_ALARM'])
                ->latest('updated_at')->limit(10)->get(),
            // Phase 19: passengers who did not answer "Is everything OK?" in time.
            'rideChecks' => RideCheck::with(['trip:id,driver_id,toda_id', 'trip.driver:id,full_name,phone_number', 'trip.toda:id,code',
                'trip.bookings' => fn ($q) => $q->where('status', 'BOARDED'), 'trip.bookings.passenger:id,full_name,phone_number'])
                ->when(TownScope::todaIds(request()->user()), fn ($q, $ids) => $q->whereIn('trip_id', fn ($t) => $t->select('id')->from('trips')->whereIn('toda_id', $ids)))
                ->where('status', 'NO_ANSWER')->where('asked_at', '>=', now()->subHours(12))->latest('asked_at')->get(),
        ]);
    }

    /** The command center checked on a ride nobody answered for (called the driver or passenger). */
    public function checkRide(Request $request, RideCheck $check, ActivityLoggerService $logger): RedirectResponse
    {
        abort_unless($check->status === 'NO_ANSWER', 409, 'This check is already closed.');
        $check->update(['status' => 'CHECKED', 'checked_by' => $request->user()->id, 'closed_at' => now()]);
        $logger->log('ride_check_checked', $check);

        return back()->with('status', 'Marked as checked.');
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

    /** An admin with towns assigned sees alerts from trips in those towns, and alerts raised outside a trip. */
    private function inTowns(Builder $query): Builder
    {
        $todaIds = TownScope::todaIds(request()->user());

        return $todaIds === null ? $query : $query->where(fn ($q) => $q->whereNull('trip_id')
            ->orWhereIn('trip_id', fn ($t) => $t->select('id')->from('trips')->whereIn('toda_id', $todaIds)));
    }

    private function incidents(): array
    {
        return $this->inTowns(SosIncident::query())->with(['reporter:id,full_name,role', 'trip:id,toda_id', 'trip.toda:id,code'])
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
