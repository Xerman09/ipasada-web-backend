<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupportOnCallShift;
use App\Services\ActivityLoggerService;
use App\Services\OnCallService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Phase 37.5: Support inbox → On-call rota. Late requests go to whoever is on call. */
class SupportOnCallController extends Controller
{
    public function index(OnCallService $onCall): View
    {
        return view('admin.support.on-call', [
            'shifts' => SupportOnCallShift::with('user:id,full_name,email')->orderBy('weekday')->orderBy('start_hour')->get()->groupBy('weekday'),
            'staff' => OnCallService::staff()->get(['id', 'full_name', 'staff_role']),
            'now' => $onCall->current(),
            'gapHours' => $onCall->gapHours(),
        ]);
    }

    public function store(Request $request, ActivityLoggerService $logger): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'uuid', Rule::in(OnCallService::staff()->pluck('id')->all())],
            'days' => ['required', 'array', 'min:1'],
            'days.*' => ['integer', Rule::in(array_keys(SupportOnCallShift::DAYS))],
            'start_hour' => ['required', 'integer', 'between:0,23'],
            'end_hour' => ['required', 'integer', 'between:1,24', 'gt:start_hour'],
        ], ['end_hour.gt' => 'The end must be after the start. For a night shift, add one until midnight and one from midnight.', 'user_id.in' => 'Pick a support agent or admin.']);

        foreach (array_unique($data['days']) as $day) {
            $shift = SupportOnCallShift::create(['user_id' => $data['user_id'], 'weekday' => (int) $day, 'start_hour' => $data['start_hour'], 'end_hour' => $data['end_hour'], 'created_by' => $request->user()->id]);
            $logger->log('support_on_call_added', $shift, null, $shift->only(['user_id', 'weekday', 'start_hour', 'end_hour']));
        }

        return back()->with('status', 'Added to the on-call rota.');
    }

    public function destroy(SupportOnCallShift $shift, ActivityLoggerService $logger): RedirectResponse
    {
        $logger->log('support_on_call_removed', $shift, $shift->only(['user_id', 'weekday', 'start_hour', 'end_hour']), null);
        $shift->delete();

        return back()->with('status', 'Removed from the on-call rota.');
    }
}
