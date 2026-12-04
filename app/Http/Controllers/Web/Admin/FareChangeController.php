<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Toda\FareScheduleController;
use App\Models\FareChangeRequest;
use App\Models\Toda;
use App\Services\FareChangeService;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Admins approve or reject the fare changes TODA presidents send, and see each TODA's fare history. */
class FareChangeController extends Controller
{
    public function __construct(private FareChangeService $fares) {}

    public function index(Request $request): View
    {
        $toda = TownScope::pickToda($request->user(), $request->query('toda'));

        return view('admin.fare-changes.index', [
            'pending' => TownScope::whereToda(FareChangeRequest::query(), $request->user())->with(['toda:id,name,code', 'requester:id,full_name'])->where('status', 'PENDING')->oldest()->get(),
            'history' => TownScope::whereToda(FareChangeRequest::query(), $request->user())->with(['toda:id,name,code', 'requester:id,full_name', 'reviewer:id,full_name'])
                ->where('status', '!=', 'PENDING')->when($toda, fn ($q) => $q->where('toda_id', $toda))
                ->latest('reviewed_at')->paginate(20)->withQueryString(),
            'todas' => TownScope::whereTown(Toda::query(), $request->user())->orderBy('name')->get(['id', 'name', 'code']),
            'toda' => $toda,
            'days' => FareScheduleController::DAYS,
        ]);
    }

    public function approve(Request $request, FareChangeRequest $fareRequest): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->decide(fn () => $this->fares->approve($fareRequest, $request->user(), $data['note'] ?? null),
            'Approved. '.($fareRequest->kind === 'FARE_RULES' ? 'New bookings in that TODA use the new fares now.' : 'The peak hour window is live.'));
    }

    public function reject(Request $request, FareChangeRequest $fareRequest): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']], [], ['note' => 'reason']);

        return $this->decide(fn () => $this->fares->reject($fareRequest, $request->user(), $data['note']), 'Rejected. The TODA sees your reason on its fare page.');
    }

    private function decide(callable $action, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (\DomainException $e) {
            return back()->withErrors(['fare' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }
}
