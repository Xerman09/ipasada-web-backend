<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FuelLog;
use App\Models\VehicleCareItem;
use App\Services\VehicleCareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phase 22, the rider app's Tricycle care screen: maintenance reminders and a fuel log. */
class VehicleCareController extends Controller
{
    public function __construct(private readonly VehicleCareService $care) {}

    /** GET /driver/vehicle-care */
    public function index(Request $request): JsonResponse
    {
        $driver = $request->user();
        $km = $this->care->latestKm($driver->id);

        return response()->json([
            'items' => $this->care->itemsFor($driver)->map(fn ($i) => $this->care->present($i, $km))->values(),
            'fuel' => $this->care->fuelSummary($driver->id),
            'fuel_logs' => FuelLog::where('driver_id', $driver->id)->orderByDesc('filled_on')->orderByDesc('created_at')->limit(30)->get()
                ->map(fn (FuelLog $f) => ['id' => $f->id, 'filled_on' => $f->filled_on->toDateString(), 'liters' => (float) $f->liters, 'amount' => (float) $f->amount, 'odometer_km' => $f->odometer_km])->values(),
        ]);
    }

    /** POST /driver/vehicle-care: a reminder of the driver's own (kind OTHER). */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validateItem($request, true);
        abort_if(VehicleCareItem::where('driver_id', $request->user()->id)->count() >= 20, 422, 'You can keep up to 20 reminders.');
        $item = VehicleCareItem::create(['driver_id' => $request->user()->id, 'kind' => 'OTHER'] + $data);

        return response()->json(['item' => $this->care->present($item, $this->care->latestKm($item->driver_id))], 201);
    }

    /** PUT /driver/vehicle-care/{item}: how often, when it was last done, or a fixed due date. */
    public function update(Request $request, VehicleCareItem $item): JsonResponse
    {
        $this->own($request, $item);
        $item->update($this->validateItem($request, $item->kind === 'OTHER'));

        return response()->json(['item' => $this->care->present($item->fresh(), $this->care->latestKm($item->driver_id))]);
    }

    /** POST /driver/vehicle-care/{item}/done {odometer_km?, due_on?}: done today. */
    public function done(Request $request, VehicleCareItem $item): JsonResponse
    {
        $this->own($request, $item);
        $data = $request->validate([
            'odometer_km' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'due_on' => ['nullable', 'date', 'after:today'],   // e.g. the next registration date
        ]);
        $item->update([
            'last_done_on' => today(),
            'last_done_km' => $data['odometer_km'] ?? ($item->every_km ? $this->care->latestKm($item->driver_id) : $item->last_done_km),
            'due_on' => $data['due_on'] ?? ($item->kind === 'REGISTRATION' ? today()->addYear() : null),
            'reminded_for' => null,
        ]);

        return response()->json(['item' => $this->care->present($item->fresh(), $this->care->latestKm($item->driver_id))]);
    }

    /** DELETE /driver/vehicle-care/{item} */
    public function destroy(Request $request, VehicleCareItem $item): JsonResponse
    {
        $this->own($request, $item);
        $item->delete();

        return response()->json(['message' => 'Reminder removed.']);
    }

    /** POST /driver/fuel-logs {filled_on, liters, amount, odometer_km?} */
    public function storeFuel(Request $request): JsonResponse
    {
        $data = $request->validate([
            'filled_on' => ['required', 'date', 'before_or_equal:today', 'after:'.now()->subYear()->toDateString()],
            'liters' => ['required', 'numeric', 'min:0.1', 'max:100'],
            'amount' => ['required', 'numeric', 'min:1', 'max:20000'],
            'odometer_km' => ['nullable', 'integer', 'min:0', 'max:9999999'],
        ]);
        $log = FuelLog::create(['driver_id' => $request->user()->id] + $data);

        return response()->json(['id' => $log->id, 'fuel' => $this->care->fuelSummary($log->driver_id)], 201);
    }

    /** DELETE /driver/fuel-logs/{log} */
    public function destroyFuel(Request $request, FuelLog $log): JsonResponse
    {
        abort_unless($log->driver_id === $request->user()->id, 404);
        $log->delete();

        return response()->json(['message' => 'Fill-up removed.']);
    }

    private function own(Request $request, VehicleCareItem $item): void
    {
        abort_unless($item->driver_id === $request->user()->id, 404);
    }

    private function validateItem(Request $request, bool $withLabel): array
    {
        $data = $request->validate([
            'label' => [$withLabel ? 'required' : 'prohibited', 'string', 'max:60'],
            'every_days' => ['nullable', 'integer', 'min:1', 'max:1825'],
            'every_km' => ['nullable', 'integer', 'min:50', 'max:100000'],
            'last_done_on' => ['nullable', 'date', 'before_or_equal:today'],
            'last_done_km' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'due_on' => ['nullable', 'date'],
        ]);

        return array_intersect_key($data, array_flip(['label', 'every_days', 'every_km', 'last_done_on', 'last_done_km', 'due_on']));
    }
}
