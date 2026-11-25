<?php

namespace App\Http\Controllers\Web\Toda;

use App\Http\Controllers\Controller;
use App\Models\DriverDocument;
use App\Models\DriverTodaMembership;
use App\Services\ActivityLoggerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Gate 5: TODA President vetting and body number endorsement.
 */
class DriverVettingController extends Controller
{
    public function __construct(private ActivityLoggerService $logger) {}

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
        $todaId = $request->user()->toda_id;

        $data = $request->validate([
            'body_number' => [
                'required', 'string', 'max:30', 'alpha_dash',
                Rule::unique('driver_toda_memberships', 'body_number')
                    ->where('toda_id', $todaId)->where('is_active', 1)->where('is_delete', 0)
                    ->ignore($membership->id),
            ],
        ], ['body_number.unique' => 'Body number :input is already assigned to another active driver in your TODA.']);

        $alreadyActiveElsewhere = DriverTodaMembership::where('driver_id', $membership->driver_id)
            ->where('is_active', true)
            ->whereKeyNot($membership->id)
            ->exists();
        if ($alreadyActiveElsewhere) {
            throw ValidationException::withMessages(['body_number' => 'This driver is still an active member of another TODA. They must leave it first.']);
        }

        DB::transaction(function () use ($membership, $data) {
            $membership->update(['body_number' => strtoupper($data['body_number']), 'is_active' => true, 'endorsed_at' => now()]);
            $membership->driver->driverProfile->update(['verification_status' => 'ENDORSED_BY_TODA']);
        });

        $this->logger->log('driver_endorsed_by_toda', $membership, null, ['body_number' => $membership->body_number]);

        return back()->with('status', ($membership->driver->full_name ?? 'Driver')." is endorsed with body number {$membership->body_number}. An administrator will give final approval.");
    }

    public function reject(Request $request, DriverTodaMembership $membership): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.min' => 'Give the driver a reason of at least 10 characters so they know what to fix.',
        ]);

        DB::transaction(function () use ($membership) {
            $membership->driver->driverProfile->update(['verification_status' => 'REJECTED']);
            $membership->delete();
        });

        $this->logger->log('driver_rejected_by_toda', $membership, null, ['reason' => $data['reason']]);

        return back()->with('status', 'The application was rejected and the reason was logged.');
    }
}
