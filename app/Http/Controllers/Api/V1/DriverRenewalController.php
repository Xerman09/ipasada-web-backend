<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DriverDocument;
use App\Services\ActivityLoggerService;
use App\Services\DriverComplianceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Rider app → Account → Documents → Renew a paper: a working driver (approved, or on hold
 * because a paper expired) sends a renewed license, MTOP or NBI clearance. It counts only once
 * an admin approves it in the portal (Admin\RenewalReviewController).
 */
class DriverRenewalController extends Controller
{
    /** Drivers past onboarding. Applicants upload papers through onboarding instead. */
    public const WORKING = ['APPROVED', 'SUSPENDED', 'EXPIRED'];

    public function __construct(
        private readonly DriverComplianceService $compliance,
        private readonly ActivityLoggerService $logger,
    ) {}

    /** GET /driver/renewals: current expiry of each renewable paper, and the driver's recent renewals. */
    public function index(Request $request): JsonResponse
    {
        $profile = $this->workingProfile($request);
        $dates = $this->compliance->expiryDates($profile);

        return response()->json([
            'papers' => collect(DriverComplianceService::RENEWABLE)->map(fn ($type) => [
                'document_type' => $type,
                'expires_on' => isset($dates[$type]) ? $dates[$type]->format('Y-m-d') : null,
            ])->values(),
            'renewals' => DriverDocument::where('driver_id', $profile->user_id)->where('is_renewal', true)
                ->latest()->limit(20)->get()->map(fn (DriverDocument $d) => self::payload($d))->values(),
        ]);
    }

    /** POST /driver/renewals (multipart) {document_type, expiration_date, file} */
    public function store(Request $request): JsonResponse
    {
        $profile = $this->workingProfile($request);
        $data = $request->validate([
            'document_type' => ['required', Rule::in(DriverComplianceService::RENEWABLE)],
            'expiration_date' => ['required', 'date_format:Y-m-d', 'after:today'],
            'file' => ['required', 'file', 'mimes:jpeg,jpg,png,pdf', 'max:10240'],
        ], [
            'expiration_date.after' => 'This paper has already expired. Send the renewed one.',
            'expiration_date.date_format' => 'Use YYYY-MM-DD, for example 2029-03-15.',
        ]);

        // Random, unguessable key in the private vault; the original file name is never kept.
        $file = $request->file('file');
        $key = "drivers/{$profile->user_id}/".hash('sha256', (string) Str::uuid()).'.'.($file->guessExtension() ?: 'bin');
        Storage::disk('private_vault')->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']);

        $document = DB::transaction(function () use ($profile, $data, $key) {
            // A new renewal of the same paper replaces one still waiting for review.
            DriverDocument::where('driver_id', $profile->user_id)->where('document_type', $data['document_type'])
                ->where('is_renewal', true)->where('is_verified', false)->whereNull('reviewed_at')->get()->each->delete();

            return DriverDocument::create([
                'driver_id' => $profile->user_id,
                'document_type' => $data['document_type'],
                'file_path' => $key,
                'expiration_date' => $data['expiration_date'],
                'is_renewal' => true,
                'is_verified' => false,
            ]);
        });
        $this->logger->log('driver_renewal_uploaded', $document, null, ['document_type' => $document->document_type]);

        return response()->json(['message' => 'Sent. An admin will check it, usually within a day.', 'renewal' => self::payload($document)], 201);
    }

    public static function payload(DriverDocument $d): array
    {
        return [
            'id' => $d->id,
            'document_type' => $d->document_type,
            'expiration_date' => $d->expiration_date?->format('Y-m-d'),
            'status' => $d->is_verified ? 'APPROVED' : ($d->reviewed_at ? 'REJECTED' : 'PENDING'),
            'rejection_reason' => $d->rejection_reason,
            'submitted_at' => $d->created_at?->toIso8601String(),
            'reviewed_at' => $d->reviewed_at?->toIso8601String(),
        ];
    }

    private function workingProfile(Request $request)
    {
        $profile = $request->user()->driverProfile;
        abort_unless($profile && in_array($profile->verification_status, self::WORKING, true), 403, 'Finish your driver application first. Upload papers in the application steps.');

        return $profile;
    }
}
