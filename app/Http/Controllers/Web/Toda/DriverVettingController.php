<?php

namespace App\Http\Controllers\Web\Toda;

use App\Http\Controllers\Controller;
use App\Models\DriverDocument;
use App\Models\DriverTodaMembership;
use App\Services\DriverVettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Gate 5: TODA President vetting and body number endorsement.
 * The endorse and reject rules live in DriverVettingService, shared with the API.
 */
class DriverVettingController extends Controller
{
    public function __construct(private DriverVettingService $vetting) {}

    public function index(Request $request): View
    {
        $todaId = $request->user()->toda_id;

        $pending = DriverTodaMembership::with(['driver:id,full_name,phone_number', 'driver.driverProfile', 'driver.vehicles'])
            ->where('toda_id', $todaId)
            ->whereNull('endorsed_at')
            ->whereHas('driver.driverProfile', fn ($q) => $q->where('verification_status', 'SUBMITTED'))
            ->oldest()
            ->get();

        $documentCounts = DriverDocument::whereIn('driver_id', $pending->pluck('driver_id'))
            ->selectRaw('driver_id, COUNT(*) AS total')
            ->groupBy('driver_id')
            ->pluck('total', 'driver_id');

        $members = DriverTodaMembership::with(['driver:id,full_name', 'driver.driverProfile:id,user_id,verification_status'])
            ->where('toda_id', $todaId)
            ->whereNotNull('endorsed_at')
            ->where('is_active', true)
            ->orderBy('body_number')
            ->get();

        return view('toda.vetting.index', compact('pending', 'documentCounts', 'members'));
    }

    public function endorse(Request $request, DriverTodaMembership $membership): RedirectResponse
    {
        $data = $request->validate(
            ['body_number' => DriverVettingService::bodyNumberRules($membership)],
            ['body_number.unique' => DriverVettingService::BODY_NUMBER_TAKEN],
        );

        $membership = $this->vetting->endorse($membership, $data['body_number']);

        return back()->with('status', ($membership->driver->full_name ?? 'Driver')." is endorsed with body number {$membership->body_number}. An administrator will give final approval.");
    }

    public function reject(Request $request, DriverTodaMembership $membership): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.min' => 'Give the driver a reason of at least 10 characters so they know what to fix.',
        ]);

        $this->vetting->reject($membership, $data['reason']);

        return back()->with('status', 'The application was rejected and the driver can see the reason.');
    }
}
