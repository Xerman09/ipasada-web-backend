<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\DriverDocument;
use App\Models\Vehicle;
use App\Services\ActivityLoggerService;
use App\Services\DriverApprovalService;
use App\Services\DriverComplianceService;
use App\Services\PushNotificationService;
use App\Support\Text;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Renewals to check: renewed licenses, MTOP franchises and NBI clearances working drivers send
 * from the rider app. Approving sets the new expiry date and, when the nightly check had put the
 * driver on hold and nothing else has expired, lets them drive again.
 */
class RenewalReviewController extends Controller
{
    public function __construct(
        private ActivityLoggerService $logger,
        private DriverComplianceService $compliance,
        private DriverApprovalService $approval,
        private PushNotificationService $push,
    ) {}

    public function index(Request $request): View
    {
        $status = in_array($request->query('status'), ['PENDING', 'APPROVED', 'REJECTED'], true) ? $request->query('status') : 'PENDING';

        $renewals = TownScope::whereDriver(DriverDocument::query(), $request->user())->where('is_renewal', true)
            ->with(['driver:id,full_name,phone_number', 'driver.driverProfile:id,user_id,verification_status,driver_code'])
            ->when($status === 'PENDING', fn ($q) => $q->where('is_verified', false)->whereNull('reviewed_at')->oldest())
            ->when($status === 'APPROVED', fn ($q) => $q->where('is_verified', true)->latest('reviewed_at'))
            ->when($status === 'REJECTED', fn ($q) => $q->where('is_verified', false)->whereNotNull('reviewed_at')->latest('reviewed_at'))
            ->paginate(25)->withQueryString();

        $base = TownScope::whereDriver(DriverDocument::query(), $request->user())->where('is_renewal', true);

        return view('admin.renewals.index', [
            'renewals' => $renewals,
            'status' => $status,
            'counts' => [
                'PENDING' => (clone $base)->where('is_verified', false)->whereNull('reviewed_at')->count(),
                'APPROVED' => (clone $base)->where('is_verified', true)->count(),
                'REJECTED' => (clone $base)->where('is_verified', false)->whereNotNull('reviewed_at')->count(),
            ],
            'labels' => DriverComplianceService::LABELS,
        ]);
    }

    public function show(DriverDocument $renewal): View
    {
        abort_unless($renewal->is_renewal, 404);
        $renewal->load(['driver.driverProfile', 'verifier:id,full_name']);
        $profile = $renewal->driver?->driverProfile;

        return view('admin.renewals.show', [
            'renewal' => $renewal,
            'profile' => $profile,
            'currentExpiry' => $profile ? ($this->compliance->expiryDates($profile)[$renewal->document_type] ?? null) : null,
            'labels' => DriverComplianceService::LABELS,
        ]);
    }

    /** The uploaded file, through a 5-minute link written to the audit trail. */
    public function file(DriverDocument $renewal): RedirectResponse
    {
        abort_unless($renewal->is_renewal, 404);

        return redirect()->away($this->approval->documentLink($renewal)['url']);
    }

    public function approve(Request $request, DriverDocument $renewal): RedirectResponse
    {
        abort_unless($renewal->is_renewal && ! $renewal->is_verified && ! $renewal->reviewed_at, 422, 'This renewal was already reviewed.');
        $profile = $renewal->driver?->driverProfile;
        abort_unless($profile, 404);
        if ($renewal->expiration_date?->isPast()) {
            return back()->withErrors(['renewal' => 'The expiry date on this renewal has already passed. Reject it and ask for a current one.']);
        }

        $lifted = DB::transaction(function () use ($request, $renewal, $profile) {
            $renewal->update(['is_verified' => true, 'verified_by' => $request->user()->id, 'reviewed_at' => now(), 'rejection_reason' => null]);
            if ($renewal->document_type === 'LTO_LICENSE') {
                $profile->update(['license_expiration_date' => $renewal->expiration_date]);
            }
            if ($renewal->document_type === 'MTOP_FRANCHISE') {
                Vehicle::where('driver_id', $profile->user_id)->where('is_active', true)->update(['mtop_expiration_date' => $renewal->expiration_date]);
            }

            return $this->compliance->liftHoldIfClear($profile->fresh());
        });

        $label = DriverComplianceService::LABELS[$renewal->document_type];
        $this->logger->log('driver_renewal_approved', $renewal, null, ['document_type' => $renewal->document_type, 'expiration_date' => $renewal->expiration_date?->toDateString(), 'hold_lifted' => $lifted]);
        if ($renewal->driver) {
            $d = $renewal->driver;
            $this->push->send($d, Text::for($d, 'Your renewed {label} is approved', ['label' => $label]),
                $lifted ? Text::for($d, 'Your account is active again. You can join a queue.') : Text::for($d, 'It is valid until {date}.', ['date' => $renewal->expiration_date->format('M j, Y')]),
                ['type' => 'RENEWAL_REVIEWED', 'document_id' => $renewal->id]);
        }

        return redirect()->route('admin.renewals.index')->with('status', 'Renewal approved.'.($lifted ? ' The driver’s hold was lifted.' : ''));
    }

    public function reject(Request $request, DriverDocument $renewal): RedirectResponse
    {
        abort_unless($renewal->is_renewal && ! $renewal->is_verified && ! $renewal->reviewed_at, 422, 'This renewal was already reviewed.');
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);

        $renewal->update(['reviewed_at' => now(), 'verified_by' => $request->user()->id, 'rejection_reason' => trim($data['reason'])]);
        $this->logger->log('driver_renewal_rejected', $renewal, null, ['document_type' => $renewal->document_type, 'reason' => $data['reason']]);
        if ($renewal->driver) {
            $d = $renewal->driver;
            $this->push->send($d, Text::for($d, 'We couldn’t accept your renewed {label}', ['label' => DriverComplianceService::LABELS[$renewal->document_type]]),
                Text::for($d, 'Open Account → Documents to see why and send it again.'), ['type' => 'RENEWAL_REVIEWED', 'document_id' => $renewal->id]);
        }

        return redirect()->route('admin.renewals.index')->with('status', 'Renewal rejected. The driver sees your reason in the app.');
    }
}
