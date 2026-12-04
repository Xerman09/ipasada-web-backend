<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\KycVerification;
use App\Models\PassengerProfile;
use App\Services\ActivityLoggerService;
use App\Services\DriverApprovalService;
use App\Services\TerminalQueueService;
use App\Support\TownScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Gate 6: Super Admin / Admin final approval with 5-minute pre-signed document links.
 */
class AdminDriverAuditController extends Controller
{
    public const STATUSES = ['SUBMITTED', 'ENDORSED_BY_TODA', 'APPROVED', 'REJECTED', 'SUSPENDED', 'EXPIRED', 'DRAFT'];

    public function __construct(private ActivityLoggerService $logger, private DriverApprovalService $approval) {}

    public function index(Request $request): View
    {
        $status = $request->query('status', 'ENDORSED_BY_TODA');
        abort_unless(in_array($status, [...self::STATUSES, 'ALL'], true), 404);

        $drivers = $this->inTowns(DriverProfile::query(), $request)->with(['user:id,full_name,phone_number', 'user.todaMemberships.toda:id,code'])
            ->when($status !== 'ALL', fn ($q) => $q->where('verification_status', $status))
            ->latest('updated_at')
            ->paginate(20)
            ->withQueryString();

        $counts = $this->inTowns(DriverProfile::query(), $request)->selectRaw('verification_status, COUNT(*) AS total')
            ->groupBy('verification_status')
            ->pluck('total', 'verification_status');

        return view('admin.drivers.index', compact('drivers', 'counts', 'status'));
    }

    /** An admin with towns assigned sees drivers in those towns' TODAs. */
    private function inTowns(Builder $query, Request $request): Builder
    {
        $todaIds = TownScope::todaIds($request->user());

        return $todaIds === null ? $query : $query->whereIn('user_id', fn ($q) => $q->select('driver_id')->from('driver_toda_memberships')->whereIn('toda_id', $todaIds));
    }

    public function show(DriverProfile $driver): View
    {
        $driver->load(['user', 'user.todaMemberships.toda', 'user.vehicles', 'user.wallet']);

        $documents = DriverDocument::with('verifier:id,full_name')
            ->where('driver_id', $driver->user_id)
            ->orderBy('document_type')
            ->get();

        $kyc = KycVerification::where('user_id', $driver->user_id)->latest()->first();

        $discount = PassengerProfile::where('user_id', $driver->user_id)->first();

        return view('admin.drivers.show', compact('driver', 'documents', 'kyc', 'discount'));
    }

    /**
     * Issues a 5-minute pre-signed link and records who viewed which document.
     */
    public function document(DriverProfile $driver, DriverDocument $document): RedirectResponse
    {
        abort_unless($document->driver_id === $driver->user_id, 404);

        return redirect()->away($this->approval->documentLink($document)['url']);
    }

    public function verifyDocument(DriverProfile $driver, DriverDocument $document, Request $request): RedirectResponse
    {
        abort_unless($document->driver_id === $driver->user_id, 404);

        $document->update(['is_verified' => true, 'verified_by' => $request->user()->id]);
        $this->logger->log('driver_document_verified', $document, null, ['document_type' => $document->document_type]);

        return back()->with('status', str_replace('_', ' ', $document->document_type).' marked as verified.');
    }

    public function approve(DriverProfile $driver): RedirectResponse
    {
        if (! in_array($driver->verification_status, DriverApprovalService::APPROVABLE, true)) {
            return back()->withErrors(['driver' => 'Only drivers endorsed by their TODA can be approved.']);
        }
        if (! TerminalQueueService::hasVerifiedLicense($driver->user)) {
            return back()->withErrors(['driver' => DriverApprovalService::NEEDS_VERIFIED_LICENSE]);
        }

        $this->approval->approve($driver);

        return redirect()->route('admin.drivers.show', $driver)->with('status', ($driver->user->full_name ?? 'Driver').' is approved and their wallet is ready.');
    }

    public function reject(DriverProfile $driver, Request $request): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.min' => 'Give the driver a reason of at least 10 characters so they know what to fix.',
        ]);

        if (! in_array($driver->verification_status, DriverApprovalService::REJECTABLE, true)) {
            return back()->withErrors(['driver' => 'Only applications still in review can be rejected.']);
        }

        $this->approval->reject($driver, $data['reason']);

        return redirect()->route('admin.drivers.show', $driver)->with('status', 'The application was rejected and the driver can see the reason.');
    }
}
