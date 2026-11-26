<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DriverDocument;
use App\Models\DriverTodaMembership;
use App\Models\KycVerification;
use App\Models\User;
use App\Services\DriverVettingService;
use App\Services\SettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * Gate 5 over the API (Task 3.3): the TODA president reviews, endorses or rejects
 * applications to their own TODA. Routes use auth:sanctum, role:TODA_PRESIDENT and toda.scope.
 */
class TodaPresidentController extends Controller
{
    public function __construct(private readonly DriverVettingService $vetting) {}

    /** GET /toda/drivers/pending */
    public function pending(Request $request): JsonResponse
    {
        $memberships = $this->pendingQuery($request)
            ->with(['driver:id,full_name,phone_number', 'driver.driverProfile', 'driver.vehicles' => fn ($q) => $q->where('is_active', true)])
            ->oldest()->get();

        $driverIds = $memberships->pluck('driver_id');
        $documents = DriverDocument::whereIn('driver_id', $driverIds)->latest()->get()->groupBy('driver_id');
        $kyc = KycVerification::whereIn('user_id', $driverIds)->latest()->get()->unique('user_id')->keyBy('user_id');

        return response()->json($memberships->map(function (DriverTodaMembership $m) use ($documents, $kyc) {
            $profile = $m->driver->driverProfile;
            $vehicle = $m->driver->vehicles->first();
            $check = $kyc->get($m->driver_id);

            return [
                'driver_id' => $m->driver_id,
                'full_name' => $m->driver->full_name,
                'phone_number' => $m->driver->phone_number,
                'requested_body_number' => $m->body_number,
                'license_number' => $profile->license_number,
                'license_expiration_date' => $profile->license_expiration_date?->toDateString(),
                'submitted_at' => $profile->updated_at,
                'kyc' => $check ? ['status' => $check->status, 'liveness_score' => (float) $check->liveness_score] : null,
                'vehicle' => $vehicle ? Arr::only($vehicle->toArray(), ['plate_number', 'mtop_number', 'mtop_expiration_date', 'make_model']) : null,
                // Types and dates only; files are opened by admins through 5-minute links (Task 3.4).
                'documents' => ($documents->get($m->driver_id) ?? collect())->unique('document_type')->values()
                    ->map(fn (DriverDocument $d) => [
                        'document_type' => $d->document_type,
                        'expiration_date' => $d->expiration_date?->toDateString(),
                        'uploaded_at' => $d->created_at,
                    ]),
            ];
        })->values());
    }

    /** POST /toda/drivers/{driver}/endorse {body_number?}: defaults to the number the driver asked for. */
    public function endorse(Request $request, User $driver): JsonResponse
    {
        $membership = $this->membershipFor($request, $driver);
        $data = $request->validate(['body_number' => ['nullable', 'string', 'max:30']]);

        $membership = $this->vetting->endorse($membership, $data['body_number'] ?? $membership->body_number);

        return response()->json([
            'message' => "{$driver->full_name} is endorsed with body number {$membership->body_number}. An administrator will give final approval.",
            'driver_id' => $driver->id,
            'body_number' => $membership->body_number,
            'verification_status' => 'ENDORSED_BY_TODA',
        ]);
    }

    /** POST /toda/drivers/{driver}/reject {notes} */
    public function reject(Request $request, User $driver): JsonResponse
    {
        $membership = $this->membershipFor($request, $driver);
        $data = $request->validate(['notes' => ['required', 'string', 'min:10', 'max:500']], [
            'notes.required' => 'Tell the driver what to fix.',
            'notes.min' => 'Give the driver a reason of at least 10 characters so they know what to fix.',
        ]);

        $this->vetting->reject($membership, $data['notes']);

        return response()->json([
            'message' => 'The application was sent back to the driver with your notes.',
            'driver_id' => $driver->id,
            'verification_status' => 'REJECTED',
        ]);
    }

    /** POST /toda/drivers/{driver}/wallet-credit {amount, reference?}: cash handed to the president (Task 6.5). */
    public function walletCredit(Request $request, User $driver, SettlementService $settlement): JsonResponse
    {
        $member = DriverTodaMembership::where('toda_id', $request->user()->toda_id)->where('driver_id', $driver->id)
            ->where('is_active', true)->whereNotNull('approved_at')->exists();
        abort_unless($member, 404, 'This driver is not an active member of your TODA.');

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'between:20,5000'],
            'reference' => ['nullable', 'string', 'max:100'],
        ], ['amount.between' => 'Cash-in must be between ₱20 and ₱5,000.']);

        $result = $settlement->topUpWallet($driver->id, (float) $data['amount'], 'TODA_CASH', null, $request->user()->id);
        if (filled($data['reference'] ?? null)) {
            $result['transaction']->update(['description' => 'TODA cash-in · ref '.$data['reference']]);
        }

        return response()->json([
            'message' => '₱'.number_format((float) $data['amount'], 2)." credited to {$driver->full_name}.",
            'balance' => (float) $result['wallet']->balance,
            'is_locked' => $result['wallet']->is_locked,
        ]);
    }

    private function pendingQuery(Request $request)
    {
        return DriverTodaMembership::where('toda_id', $request->user()->toda_id)
            ->whereNull('endorsed_at')
            ->whereHas('driver.driverProfile', fn ($q) => $q->where('verification_status', 'SUBMITTED'));
    }

    /** The driver's application to the president's own TODA; anything else is a 404. */
    private function membershipFor(Request $request, User $driver): DriverTodaMembership
    {
        return DriverTodaMembership::where('toda_id', $request->user()->toda_id)
            ->where('driver_id', $driver->id)->whereNull('endorsed_at')->latest()->first()
            ?? abort(404, 'No application from this driver is waiting in your TODA.');
    }
}
