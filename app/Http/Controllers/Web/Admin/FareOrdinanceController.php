<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\FareOrdinance;
use App\Models\Toda;
use App\Services\ActivityLoggerService;
use App\Services\FareOrdinanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Phase 25: admins record each town's tricycle fare ordinance. The newest one in effect is the
 * ceiling for TODA fares (FareOrdinanceService); older ones stay as history.
 */
class FareOrdinanceController extends Controller
{
    public function __construct(private ActivityLoggerService $logger) {}

    public function index(Request $request, FareOrdinanceService $ordinances): View
    {
        $towns = Toda::query()->distinct()->orderBy('lgu_municipality')->pluck('lgu_municipality')->filter()->values();
        $town = $towns->contains($request->query('town')) ? $request->query('town') : $towns->first();

        return view('admin.ordinances.index', [
            'towns' => $towns,
            'town' => $town,
            'current' => $town ? $ordinances->currentForTown($town) : [],
            'list' => FareOrdinance::with('creator:id,full_name')->when($town, fn ($q) => $q->where('lgu_municipality', $town))
                ->orderByDesc('effective_from')->orderByDesc('created_at')->get(),
            'matrix' => $town ? $ordinances->matrix($town) : collect(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'lgu_municipality' => ['required', 'string', Rule::exists('todas', 'lgu_municipality')->where('is_delete', 0)],
            'ordinance_number' => ['required', 'string', 'max:60'],
            'trip_type' => ['required', Rule::in(FareOrdinanceService::TYPES)],
            'base_fare' => ['required', 'numeric', 'between:0,500'],
            'base_distance_meters' => ['required', 'integer', 'between:0,20000'],
            'per_km_rate' => ['required', 'numeric', 'between:0,200'],
            'night_differential_fee' => ['required', 'numeric', 'between:0,200'],
            'max_peak_multiplier' => ['required', 'numeric', 'between:1,3'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [], ['lgu_municipality' => 'town', 'max_peak_multiplier' => 'peak multiplier']);

        $ordinance = FareOrdinance::create([...$data, 'created_by' => $request->user()->id]);
        $this->logger->log('fare_ordinance_recorded', $ordinance, null, $data);

        return redirect()->route('admin.ordinances.index', ['town' => $data['lgu_municipality']])
            ->with('status', "Ordinance {$ordinance->ordinance_number} recorded. TODA fare requests above it are refused from {$ordinance->effective_from->format('M j, Y')}.");
    }

    public function destroy(FareOrdinance $ordinance): RedirectResponse
    {
        $ordinance->delete();
        $this->logger->log('fare_ordinance_removed', $ordinance);

        return redirect()->route('admin.ordinances.index', ['town' => $ordinance->lgu_municipality])->with('status', "Ordinance {$ordinance->ordinance_number} removed.");
    }
}
