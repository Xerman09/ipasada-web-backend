<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\FraudFlag;
use App\Models\User;
use App\Services\FraudScanService;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Fraud flags found by the scan: an admin checks each and dismisses it or records what was done. */
class FraudFlagController extends Controller
{
    public const TABS = ['OPEN' => 'To review', 'ACTIONED' => 'Acted on', 'DISMISSED' => 'Dismissed'];

    public function __construct(private FraudScanService $scan) {}

    public function index(Request $request): View
    {
        $status = array_key_exists($request->query('status'), self::TABS) ? $request->query('status') : 'OPEN';
        $type = array_key_exists((string) $request->query('type'), FraudFlag::LABELS) ? $request->query('type') : null;

        // Phase 35.6: limited to the admin's towns where the flagged person's town is known.
        $flags = TownScope::whereUser(FraudFlag::with(['user:id,full_name,phone_number,role', 'relatedUser:id,full_name,phone_number,role', 'reviewer:id,full_name']), $request->user())
            ->where('status', $status)->when($type, fn ($q) => $q->where('type', $type))
            ->orderByDesc($status === 'OPEN' ? 'last_seen_at' : 'reviewed_at')->paginate(20)->withQueryString();

        // Names for the accounts listed in shared-phone evidence.
        $ids = $flags->getCollection()->flatMap(fn ($f) => Arr::pluck($f->evidence['accounts'] ?? [], 'id'))->unique();
        $people = User::withoutGlobalScopes()->whereIn('id', $ids)->get(['id', 'full_name', 'phone_number', 'role', 'is_delete'])->keyBy('id');

        return view('admin.fraud.index', [
            'flags' => $flags, 'people' => $people, 'status' => $status, 'type' => $type,
            'counts' => TownScope::whereUser(FraudFlag::query(), $request->user())->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    public function review(Request $request, FraudFlag $flag): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['DISMISSED', 'ACTIONED'])],
            'note' => ['required', 'string', 'min:5', 'max:500'],
        ], [], ['note' => 'note']);

        try {
            $data['decision'] === 'DISMISSED'
                ? $this->scan->dismiss($flag, $request->user(), $data['note'])
                : $this->scan->markActioned($flag, $request->user(), $data['note']);
        } catch (\DomainException $e) {
            return back()->withErrors(['flag' => $e->getMessage()]);
        }

        return back()->with('status', $data['decision'] === 'DISMISSED'
            ? 'Dismissed. It comes back only if the activity grows.'
            : 'Recorded as acted on.');
    }

    public function scanNow(): RedirectResponse
    {
        $raised = $this->scan->scan();

        return back()->with('status', $raised ? "Scan done: {$raised} new or reopened flag".($raised === 1 ? '' : 's').'.' : 'Scan done: nothing new.');
    }
}
