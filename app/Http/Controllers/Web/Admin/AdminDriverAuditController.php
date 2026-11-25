<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\DriverWallet;
use App\Models\KycVerification;
use App\Models\PassengerProfile;
use App\Services\ActivityLoggerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

/**
 * Gate 6: Super Admin / Admin final approval with 5-minute pre-signed document links.
 */
class AdminDriverAuditController extends Controller
{
    public const STATUSES = ['SUBMITTED', 'ENDORSED_BY_TODA', 'APPROVED', 'REJECTED', 'SUSPENDED', 'EXPIRED', 'DRAFT'];

    public function __construct(private ActivityLoggerService $logger) {}

    public function index(Request $request): View
    {
        $status = $request->query('status', 'ENDORSED_BY_TODA');
        abort_unless(in_array($status, [...self::STATUSES, 'ALL'], true), 404);

        $drivers = DriverProfile::with(['user:id,full_name,phone_number', 'user.todaMemberships.toda:id,code'])
            ->when($status !== 'ALL', fn ($q) => $q->where('verification_status', $status))
            ->latest('updated_at')
            ->paginate(20)
            ->withQueryString();

        $counts = DriverProfile::selectRaw('verification_status, COUNT(*) AS total')
            ->groupBy('verification_status')
            ->pluck('total', 'verification_status');

        return view('admin.drivers.index', compact('drivers', 'counts', 'status'));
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

        $this->logger->log('driver_document_viewed', $document, null, [
            'document_type' => $document->document_type,
            'driver_id' => $driver->user_id,
        ]);

        return redirect()->away(
            Storage::disk('private_vault')->temporaryUrl($document->file_path, now()->addMinutes(5))
        );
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
        if (! in_array($driver->verification_status, ['ENDORSED_BY_TODA', 'SUSPENDED', 'EXPIRED'], true)) {
            return back()->withErrors(['driver' => 'Only drivers endorsed by their TODA can be approved.']);
        }

        DB::transaction(function () use ($driver) {
            $driver->update(['verification_status' => 'APPROVED']);
            $driver->user->todaMemberships()->whereNotNull('endorsed_at')->whereNull('approved_at')->update(['approved_at' => now()]);
            DriverWallet::firstOrCreate(['driver_id' => $driver->user_id], ['balance' => 0.00, 'is_locked' => false]);
        });

        // FCM "Your driver account is fully approved!" is sent once push delivery lands (Phase 3).
        return redirect()->route('admin.drivers.show', $driver)->with('status', ($driver->user->full_name ?? 'Driver').' is approved and their wallet is ready.');
    }

    public function reject(DriverProfile $driver, Request $request): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.min' => 'Give the driver a reason of at least 10 characters so they know what to fix.',
        ]);

        $old = $driver->verification_status;
        $driver->update(['verification_status' => 'REJECTED']);
        $this->logger->log('driver_rejected', $driver, ['verification_status' => $old], [
            'verification_status' => 'REJECTED',
            'reason' => $data['reason'],
        ]);

        return redirect()->route('admin.drivers.show', $driver)->with('status', 'The application was rejected and the reason was logged.');
    }
}
