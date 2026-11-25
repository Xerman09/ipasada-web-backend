<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\KycVerification;
use App\Models\User;
use App\Services\DriverApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Gate 6 over the API (Task 3.4): final approval and 5-minute document links.
 * Routes use auth:sanctum and role:SUPER_ADMIN,ADMIN. {driver} is the driver's user id.
 */
class AdminDriverApprovalController extends Controller
{
    public function __construct(private readonly DriverApprovalService $approval) {}

    /** GET /admin/drivers?status=ENDORSED_BY_TODA (the default): the approval queue. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', 'in:DRAFT,SUBMITTED,ENDORSED_BY_TODA,APPROVED,REJECTED,SUSPENDED,EXPIRED']]);

        $profiles = DriverProfile::with(['user:id,full_name,phone_number', 'user.todaMemberships' => fn ($q) => $q->where('is_active', true)->with('toda:id,name,code')])
            ->where('verification_status', $data['status'] ?? 'ENDORSED_BY_TODA')
            ->oldest('updated_at')->limit(200)->get();

        return response()->json($profiles->map(fn (DriverProfile $p) => [
            'driver_id' => $p->user_id,
            'full_name' => $p->user?->full_name,
            'phone_number' => $p->user?->phone_number,
            'verification_status' => $p->verification_status,
            'toda' => $p->user?->todaMemberships->first()?->toda?->only(['name', 'code']),
            'body_number' => $p->user?->todaMemberships->first()?->body_number,
            'updated_at' => $p->updated_at,
        ])->values());
    }

    /** GET /admin/drivers/{driver}: everything needed to decide, documents listed by id. */
    public function show(User $driver): JsonResponse
    {
        $profile = $this->profileOf($driver);
        $kyc = KycVerification::where('user_id', $driver->id)->latest()->first();
        $membership = $driver->todaMemberships()->with('toda:id,name,code')->latest()->first();

        return response()->json([
            'driver_id' => $driver->id,
            'full_name' => $driver->full_name,
            'phone_number' => $driver->phone_number,
            'verification_status' => $profile->verification_status,
            'rejection_reason' => $profile->rejection_reason,
            'license_number' => $profile->license_number,
            'license_expiration_date' => $profile->license_expiration_date?->toDateString(),
            'toda' => $membership ? [
                'name' => $membership->toda?->name, 'code' => $membership->toda?->code,
                'body_number' => $membership->body_number, 'endorsed_at' => $membership->endorsed_at,
            ] : null,
            'kyc' => $kyc ? ['status' => $kyc->status, 'liveness_score' => (float) $kyc->liveness_score, 'id_type' => $kyc->id_type] : null,
            'vehicles' => $driver->vehicles()->where('is_active', true)->get(['id', 'plate_number', 'mtop_number', 'mtop_expiration_date', 'make_model', 'chassis_number', 'engine_number']),
            'documents' => DriverDocument::where('driver_id', $driver->id)->orderBy('document_type')->latest()->get()
                ->map(fn (DriverDocument $d) => [
                    'id' => $d->id,
                    'document_type' => $d->document_type,
                    'expiration_date' => $d->expiration_date?->toDateString(),
                    'is_verified' => $d->is_verified,
                    'uploaded_at' => $d->created_at,
                ]),
        ]);
    }

    /** GET /admin/drivers/{driver}/documents/{document}: a link that works for 300 seconds. */
    public function document(User $driver, DriverDocument $document): JsonResponse
    {
        abort_unless($document->driver_id === $driver->id, 404, 'This document does not belong to this driver.');

        $link = $this->approval->documentLink($document);

        return response()->json([
            'document_id' => $document->id,
            'document_type' => $document->document_type,
            'url' => $link['url'],
            'expires_at' => $link['expires_at']->toIso8601String(),
            'expires_in' => DriverApprovalService::LINK_TTL_SECONDS,
        ]);
    }

    /** POST /admin/drivers/{driver}/approve */
    public function approve(User $driver): JsonResponse
    {
        $profile = $this->profileOf($driver);
        $this->approval->approve($profile);

        return response()->json([
            'message' => "{$driver->full_name} is approved and their wallet is ready.",
            'driver_id' => $driver->id,
            'verification_status' => 'APPROVED',
            'wallet_balance' => (float) $driver->wallet()->value('balance'),
        ]);
    }

    /** POST /admin/drivers/{driver}/reject {reason} */
    public function reject(Request $request, User $driver): JsonResponse
    {
        $profile = $this->profileOf($driver);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.required' => 'Tell the driver what to fix.',
            'reason.min' => 'Give the driver a reason of at least 10 characters so they know what to fix.',
        ]);

        $this->approval->reject($profile, $data['reason']);

        return response()->json([
            'message' => 'The application was sent back to the driver with your reason.',
            'driver_id' => $driver->id,
            'verification_status' => 'REJECTED',
        ]);
    }

    private function profileOf(User $driver): DriverProfile
    {
        return $driver->driverProfile ?? abort(404, 'This user is not a driver.');
    }
}
