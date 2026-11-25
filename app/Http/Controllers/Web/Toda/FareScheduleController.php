<?php

namespace App\Http\Controllers\Web\Toda;

use App\Http\Controllers\Controller;
use App\Models\FareRule;
use App\Models\PeakHourSchedule;
use App\Services\ActivityLoggerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FareScheduleController extends Controller
{
    public const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    public function __construct(private ActivityLoggerService $logger) {}

    public function index(Request $request): View
    {
        $todaId = $request->user()->toda_id;

        $rules = collect(['IRIDE', 'WERIDE'])->mapWithKeys(fn ($type) => [
            $type => FareRule::firstOrNew(['toda_id' => $todaId, 'trip_type' => $type], [
                'base_fare' => 15, 'base_distance_meters' => 1000, 'per_km_rate' => 5, 'night_differential_fee' => 0, 'is_active' => true,
            ]),
        ]);

        $peaks = PeakHourSchedule::where('toda_id', $todaId)->orderBy('day_of_week')->orderBy('start_time')->get();

        return view('toda.fares.index', ['rules' => $rules, 'peaks' => $peaks, 'days' => self::DAYS]);
    }

    public function updateFares(Request $request): RedirectResponse
    {
        $todaId = $request->user()->toda_id;

        $data = $request->validate([
            'fares' => ['required', 'array'],
            'fares.*.base_fare' => ['required', 'numeric', 'between:0,500'],
            'fares.*.base_distance_meters' => ['required', 'integer', 'between:0,20000'],
            'fares.*.per_km_rate' => ['required', 'numeric', 'between:0,200'],
            'fares.*.night_differential_fee' => ['required', 'numeric', 'between:0,200'],
        ], [], [
            'fares.*.base_fare' => 'base fare', 'fares.*.base_distance_meters' => 'base distance',
            'fares.*.per_km_rate' => 'per km rate', 'fares.*.night_differential_fee' => 'night differential',
        ]);

        foreach (['IRIDE', 'WERIDE'] as $type) {
            if (! isset($data['fares'][$type])) {
                continue;
            }
            $rule = FareRule::firstOrNew(['toda_id' => $todaId, 'trip_type' => $type]);
            $old = $rule->exists ? $rule->only(['base_fare', 'base_distance_meters', 'per_km_rate', 'night_differential_fee']) : null;
            $rule->fill([...$data['fares'][$type], 'is_active' => $request->boolean("fares.$type.is_active", true)])->save();
            $this->logger->log('fare_rule_updated', $rule, $old, $rule->only(['base_fare', 'base_distance_meters', 'per_km_rate', 'night_differential_fee']));
        }

        return back()->with('status', 'Fare rules saved. New bookings use them right away.');
    }

    public function storePeak(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'day_of_week' => ['required', 'integer', 'between:0,6'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'multiplier' => ['required', 'numeric', 'between:1,3'],
        ], ['end_time.after' => 'The window must end after it starts.']);

        $peak = PeakHourSchedule::create([...$data, 'toda_id' => $request->user()->toda_id, 'is_active' => true]);
        $this->logger->log('peak_hour_created', $peak, null, $data);

        return back()->with('status', 'Peak hour window added for '.self::DAYS[$data['day_of_week']].'.');
    }

    public function destroyPeak(PeakHourSchedule $peak): RedirectResponse
    {
        $peak->delete();
        $this->logger->log('peak_hour_deleted', $peak);

        return back()->with('status', 'Peak hour window removed.');
    }
}
