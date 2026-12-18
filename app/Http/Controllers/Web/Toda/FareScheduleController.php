<?php

namespace App\Http\Controllers\Web\Toda;

use App\Http\Controllers\Controller;
use App\Models\FareChangeRequest;
use App\Models\FareRule;
use App\Models\PeakHourSchedule;
use App\Services\ActivityLoggerService;
use App\Services\ErrandService;
use App\Services\FareChangeService;
use App\Services\FareOrdinanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FareScheduleController extends Controller
{
    public const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    public function __construct(private ActivityLoggerService $logger, private FareChangeService $fares) {}

    public function index(Request $request): View
    {
        $todaId = $request->user()->toda_id;

        $rules = collect(['IRIDE', 'WERIDE'])->mapWithKeys(fn ($type) => [
            $type => FareRule::firstOrNew(['toda_id' => $todaId, 'trip_type' => $type], [
                'base_fare' => 15, 'base_distance_meters' => 1000, 'per_km_rate' => 5, 'night_differential_fee' => 0, 'is_active' => true,
            ]),
        ]);

        $peaks = PeakHourSchedule::where('toda_id', $todaId)->orderBy('day_of_week')->orderBy('start_time')->get();
        $requests = FareChangeRequest::with('reviewer:id,full_name')->where('toda_id', $todaId)->latest()->limit(15)->get();

        return view('toda.fares.index', [
            'rules' => $rules, 'peaks' => $peaks, 'days' => self::DAYS,
            'pending' => $requests->where('status', 'PENDING')->values(),
            'history' => $requests->where('status', '!=', 'PENDING')->values(),
            // Phase 25: the town's fare ordinance, the ceiling for these fares.
            'ordinances' => app(FareOrdinanceService::class)->currentForTown($request->attributes->get('currentToda')->lgu_municipality),
            'systemPabiliMax' => ErrandService::setting('ERRAND_MAX_BUDGET'),
        ]);
    }

    /** TODA areas: whether the town's other TODAs may take a ride in this TODA's area when it has no driver waiting. */
    public function updateArea(Request $request): RedirectResponse
    {
        $toda = $request->attributes->get('currentToda');
        $old = $toda->only(['neighbors_can_help']);
        $toda->update(['neighbors_can_help' => $request->boolean('neighbors_can_help')]);
        $this->logger->log('toda_area_sharing_changed', $toda, $old, $toda->only(['neighbors_can_help']));

        return back()->with('status', $toda->neighbors_can_help
            ? 'Neighbouring TODAs in your town can now take rides in your area when none of your drivers is waiting.'
            : 'Only your TODA picks up in your area now.');
    }

    /** Phase 38.3: the TODA's own pabili limit, up to the system's; empty uses the system's. */
    public function updatePabiliLimit(Request $request): RedirectResponse
    {
        $toda = $request->attributes->get('currentToda');
        $system = ErrandService::setting('ERRAND_MAX_BUDGET');
        $data = $request->validate(
            ['pabili_max_budget' => ['nullable', 'integer', 'min:50', 'max:'.$system]],
            ['pabili_max_budget.max' => "The limit can be up to ₱{$system}, iPasada's limit."],
            ['pabili_max_budget' => 'pabili limit'],
        );
        $old = $toda->only(['pabili_max_budget']);
        $toda->update(['pabili_max_budget' => $data['pabili_max_budget'] ?? null]);
        $this->logger->log('toda_pabili_limit_changed', $toda, $old, $toda->only(['pabili_max_budget']));

        return back()->with('status', $toda->pabili_max_budget
            ? 'Passengers can now ask your drivers to buy up to ₱'.number_format((int) $toda->pabili_max_budget).' of items.'
            : "Pabili now uses iPasada's limit of ₱".number_format($system).'.');
    }

    public function updateFares(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'fares' => ['required', 'array'],
            'fares.*.base_fare' => ['required', 'numeric', 'between:0,500'],
            'fares.*.base_distance_meters' => ['required', 'integer', 'between:0,20000'],
            'fares.*.per_km_rate' => ['required', 'numeric', 'between:0,200'],
            'fares.*.night_differential_fee' => ['required', 'numeric', 'between:0,200'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [], [
            'fares.*.base_fare' => 'base fare', 'fares.*.base_distance_meters' => 'base distance',
            'fares.*.per_km_rate' => 'per km rate', 'fares.*.night_differential_fee' => 'night differential',
        ]);

        $rules = [];
        foreach (['IRIDE', 'WERIDE'] as $type) {
            if (isset($data['fares'][$type])) {
                $rules[$type] = [...$data['fares'][$type], 'is_active' => $request->boolean("fares.$type.is_active", true)];
            }
        }

        try {
            $sent = $this->fares->proposeRules($request->user(), $rules, $data['note'] ?? null);
        } catch (\DomainException $e) {
            return back()->withInput()->withErrors(['fare' => $e->getMessage()]);
        }

        return back()->with('status', $sent
            ? 'Fare change sent to the admin. Current fares stay until it is approved.'
            : 'No changes to send: these are already your fares.');
    }

    public function storePeak(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'day_of_week' => ['required', 'integer', 'between:0,6'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'multiplier' => ['required', 'numeric', 'between:1,3'],
        ], ['end_time.after' => 'The window must end after it starts.']);

        try {
            $this->fares->proposePeak($request->user(), [...$data, 'day_of_week' => (int) $data['day_of_week'], 'multiplier' => round((float) $data['multiplier'], 2)], null);
        } catch (\DomainException $e) {
            return back()->withInput()->withErrors(['fare' => $e->getMessage()]);
        }

        return back()->with('status', 'Peak hour window for '.self::DAYS[$data['day_of_week']].' sent to the admin for approval.');
    }

    public function withdraw(Request $request, FareChangeRequest $fareRequest): RedirectResponse
    {
        abort_unless($fareRequest->toda_id === $request->user()->toda_id, 403);
        try {
            $this->fares->withdraw($fareRequest);
        } catch (\DomainException $e) {
            return back()->withErrors(['fare' => $e->getMessage()]);
        }

        return back()->with('status', 'Request withdrawn.');
    }

    public function destroyPeak(PeakHourSchedule $peak): RedirectResponse
    {
        $peak->delete();
        $this->logger->log('peak_hour_deleted', $peak);

        return back()->with('status', 'Peak hour window removed.');
    }
}
