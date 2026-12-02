<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\DriverIncentive;
use App\Models\IncentiveAward;
use App\Models\Toda;
use App\Services\ActivityLoggerService;
use App\Services\IncentiveService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Phase 22, driver bonuses in the portal. An admin sets iPasada-funded goals, streaks and boosts
 * for every TODA or one TODA (paid into the wallet). A TODA president sets bonuses for their own
 * drivers that the TODA pays in cash, and marks them paid here.
 */
class IncentiveManagerController extends Controller
{
    public function __construct(private readonly IncentiveService $incentives, private readonly ActivityLoggerService $logger) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $awards = IncentiveAward::with(['incentive:id,name,kind', 'driver:id,full_name'])
            ->when(! $isAdmin, fn ($q) => $q->where('toda_id', $user->toda_id));

        return view('incentives.index', [
            'isAdmin' => $isAdmin,
            'routes' => $isAdmin ? 'admin.incentives' : 'toda.incentives',
            'incentives' => DriverIncentive::with(['toda:id,code', 'creator:id,full_name'])->withCount('awards')->withSum('awards', 'amount')
                ->when(! $isAdmin, fn ($q) => $q->forTodas([$user->toda_id]))
                ->orderByDesc('is_active')->latest()->get(),
            'awards' => (clone $awards)->latest()->limit(30)->get(),
            'unpaid' => $isAdmin ? null : (clone $awards)->where('funded_by', 'TODA')->whereNull('paid_at')->get(),
            'monthTotal' => (float) (clone $awards)->where('created_at', '>=', now()->startOfMonth())->sum('amount'),
            'todas' => $isAdmin ? Toda::orderBy('name')->get(['id', 'name', 'code']) : collect(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $kind = $request->input('kind');
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(DriverIncentive::KINDS))],
            'name' => ['required', 'string', 'max:80'],
            'amount' => ['required', 'numeric', 'min:1', $kind === 'BOOST' ? 'max:50' : 'max:2000'],
            'toda_id' => [$isAdmin ? 'nullable' : 'prohibited', 'uuid', Rule::exists('todas', 'id')],
            'period' => [Rule::requiredIf($kind === 'GOAL'), 'nullable', Rule::in(['DAY', 'WEEK'])],
            'target_rides' => [Rule::requiredIf($kind !== 'BOOST'), 'nullable', 'integer', 'min:1', 'max:300'],
            'streak_days' => [Rule::requiredIf($kind === 'STREAK'), 'nullable', 'integer', 'min:2', 'max:14'],
            'boost_days' => ['nullable', 'array'],
            'boost_days.*' => ['integer', 'between:0,6'],
            'boost_from' => ['nullable', 'date_format:H:i', 'required_with:boost_to'],
            'boost_to' => ['nullable', 'date_format:H:i', 'required_with:boost_from', 'different:boost_from'],
            'run_for_hours' => ['nullable', 'integer', 'min:1', 'max:24'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:now'],
        ], [
            'amount.max' => $kind === 'BOOST' ? 'A boost can add at most ₱50 per passenger.' : 'A bonus can be at most ₱2,000.',
            'ends_at.after' => 'The end must be in the future.',
            'boost_to.different' => 'The boost must end at a different time than it starts.',
        ]);

        $starts = filled($data['starts_at'] ?? null) ? Carbon::parse($data['starts_at'], 'Asia/Manila') : now();
        $ends = filled($data['run_for_hours'] ?? null) && $kind === 'BOOST'
            ? $starts->copy()->addHours((int) $data['run_for_hours'])
            : (filled($data['ends_at'] ?? null) ? Carbon::parse($data['ends_at'], 'Asia/Manila') : null);
        if ($ends && $ends->lte($starts)) {
            return back()->withInput()->withErrors(['ends_at' => 'The end must be after the start.']);
        }
        $days = collect($data['boost_days'] ?? [])->map(fn ($d) => (int) $d)->unique()->sort()->values();

        $incentive = DriverIncentive::create([
            'toda_id' => $isAdmin ? ($data['toda_id'] ?? null) : $user->toda_id,
            'funded_by' => $isAdmin ? 'IPASADA' : 'TODA',
            'kind' => $kind,
            'name' => trim($data['name']),
            'amount' => round((float) $data['amount'], 2),
            'period' => $kind === 'GOAL' ? $data['period'] : null,
            'target_rides' => $kind === 'BOOST' ? null : (int) $data['target_rides'],
            'streak_days' => $kind === 'STREAK' ? (int) $data['streak_days'] : null,
            'boost_days' => $kind === 'BOOST' && $days->isNotEmpty() && $days->count() < 7 ? $days->implode(',') : null,
            'boost_from' => $kind === 'BOOST' ? ($data['boost_from'] ?? null) : null,
            'boost_to' => $kind === 'BOOST' ? ($data['boost_to'] ?? null) : null,
            'starts_at' => $starts,
            'ends_at' => $ends,
            'created_by' => $user->id,
        ]);
        $this->logger->log('incentive_created', $incentive, null, $incentive->only(['kind', 'amount', 'toda_id', 'funded_by']));

        return redirect()->route(($isAdmin ? 'admin' : 'toda').'.incentives.index')->with('status', '“'.$incentive->name.'” is set: '.$incentive->describe().'.');
    }

    /** Switch a bonus off (or back on). */
    public function toggle(Request $request, string $incentiveId): RedirectResponse
    {
        $user = $request->user();
        $incentive = DriverIncentive::findOrFail($incentiveId);
        abort_unless($user->isAdmin() ? $incentive->funded_by === 'IPASADA' : ($incentive->funded_by === 'TODA' && $incentive->toda_id === $user->toda_id), 404);
        $incentive->update(['is_active' => ! $incentive->is_active]);
        $this->logger->log($incentive->is_active ? 'incentive_switched_on' : 'incentive_switched_off', $incentive);

        return back()->with('status', '“'.$incentive->name.'” is '.($incentive->is_active ? 'on' : 'off').'.');
    }

    /** The TODA paid a cash bonus. */
    public function markPaid(Request $request, string $awardId): RedirectResponse
    {
        $award = IncentiveAward::where('toda_id', $request->user()->toda_id)->findOrFail($awardId);
        $this->incentives->markPaid($award, $request->user());

        return back()->with('status', 'Marked paid.');
    }
}
