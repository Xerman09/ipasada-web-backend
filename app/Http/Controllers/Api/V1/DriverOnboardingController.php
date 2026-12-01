<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\IdentityBlacklist;
use App\Models\KycVerification;
use App\Models\Toda;
use App\Models\User;
use App\Models\Vehicle;
use App\Rules\UniqueActiveTodaMembership;
use App\Rules\ValidYellowPlateFormat;
use App\Services\ActivityLoggerService;
use App\Support\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Driver onboarding gates 1-4 (Task 3.1): profile and LTO license, encrypted
 * document vault uploads, and vehicle registration, then submission for TODA vetting.
 */
class DriverOnboardingController extends Controller
{
    public const DOCUMENT_TYPES = ['LTO_LICENSE', 'NBI_CLEARANCE', 'MTOP_FRANCHISE', 'VEHICLE_OR', 'VEHICLE_CR', 'TODA_ENDORSEMENT'];

    /** Needed before submitting; the TODA endorsement letter is optional because the president endorses in the portal. */
    public const REQUIRED_DOCUMENTS = ['LTO_LICENSE', 'NBI_CLEARANCE', 'MTOP_FRANCHISE', 'VEHICLE_OR', 'VEHICLE_CR'];

    /** Documents whose expiry the nightly compliance sweep tracks. */
    private const EXPIRING_DOCUMENTS = ['LTO_LICENSE', 'NBI_CLEARANCE', 'MTOP_FRANCHISE'];

    /** A tricycle MTOP franchise must stay valid longer than this when registering. */
    public const MTOP_MIN_VALID_DAYS = 30;

    /** While the TODA or admin is reviewing, nothing can change. */
    private const UNDER_REVIEW = ['SUBMITTED', 'ENDORSED_BY_TODA'];

    public function __construct(private readonly ActivityLoggerService $logger) {}

    /** GET /driver/todas: TODAs a driver can apply to. */
    public function todas(): JsonResponse
    {
        return response()->json(Toda::orderBy('name')->get(['id', 'name', 'code', 'lgu_municipality']));
    }

    /** GET /driver/onboarding: progress through the gates. */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->progress($request->user()));
    }

    /** POST /driver/profile: personal details, LTO license and the TODA applied to. */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = $this->editableProfile($user);

        $data = $request->validate([
            ...PersonName::rules(),
            'email' => ['nullable', 'email', 'max:255'],
            'license_number' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9-]+$/'],
            'license_expiration_date' => ['required', 'date', 'after:today'],
            'toda_id' => ['required', 'uuid', Rule::exists('todas', 'id')->where('is_delete', 0), new UniqueActiveTodaMembership($user->id)],
            'requested_body_number' => ['required', 'string', 'max:30', 'alpha_dash'],
        ], [
            'license_expiration_date.after' => 'Your driver\'s license has expired. Renew it first.',
            'toda_id.exists' => 'Choose a TODA from the list.',
        ] + PersonName::MESSAGES);

        $license = strtoupper($data['license_number']);
        if (IdentityBlacklist::hasLicense($license)) {
            abort(403, 'This license number cannot be used to register. Contact iTrike support.');
        }
        if (DriverProfile::where('license_number', $license)->where('id', '!=', $profile->id)->exists()) {
            throw ValidationException::withMessages(['license_number' => 'This license number is already registered to another driver.']);
        }

        DB::transaction(function () use ($user, $profile, $data, $license) {
            $user->update([...PersonName::attributes($data), 'email' => $data['email'] ?? null]);
            $profile->update(['license_number' => $license, 'license_expiration_date' => $data['license_expiration_date']]);

            // One pending application at a time; switching TODA moves it.
            $pending = $user->todaMemberships()->whereNull('endorsed_at')->where('is_active', false)->latest()->first();
            $values = ['toda_id' => $data['toda_id'], 'body_number' => strtoupper($data['requested_body_number'])];
            $pending ? $pending->update($values) : DriverTodaMembership::create($values + ['driver_id' => $user->id, 'is_active' => false]);
        });

        return response()->json(['message' => 'Your details are saved.', ...$this->progress($user->fresh())]);
    }

    /** POST /driver/documents (multipart: document_type, file, expiration_date) into the private vault. */
    public function uploadDocument(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = $this->profileOf($user);
        if (in_array($profile->verification_status, self::UNDER_REVIEW, true)) {
            abort(403, 'Your application is being reviewed. You can upload documents again after the review.');
        }
        if (in_array($profile->verification_status, DriverRenewalController::WORKING, true)) {
            abort(409, 'Your application is already approved. Send a renewed paper from Account → Documents instead.');
        }

        $data = $request->validate([
            'document_type' => ['required', Rule::in(self::DOCUMENT_TYPES)],
            'file' => ['required', 'file', 'mimes:jpeg,jpg,png,pdf', 'max:10240'],
            'expiration_date' => [Rule::requiredIf(in_array($request->input('document_type'), self::EXPIRING_DOCUMENTS, true)), 'nullable', 'date', 'after:today'],
        ], [
            'expiration_date.required' => 'Enter the expiry date printed on this document.',
            'expiration_date.after' => 'This document has expired. Upload a current one.',
        ]);

        // Random, unguessable key; the original file name is never kept.
        $file = $request->file('file');
        $key = "drivers/{$user->id}/".hash('sha256', (string) Str::uuid()).'.'.($file->guessExtension() ?: 'bin');
        Storage::disk('private_vault')->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']);

        $document = DB::transaction(function () use ($user, $data, $key) {
            // The newest copy replaces older unverified ones of the same type.
            DriverDocument::where('driver_id', $user->id)->where('document_type', $data['document_type'])
                ->where('is_verified', false)->get()->each->delete();

            return DriverDocument::create([
                'driver_id' => $user->id,
                'document_type' => $data['document_type'],
                'file_path' => $key,
                'expiration_date' => $data['expiration_date'] ?? null,
            ]);
        });

        $this->logger->log('driver_document_uploaded', $document, null, ['document_type' => $document->document_type]);

        return response()->json([
            'message' => 'Document uploaded.',
            'document' => $this->documentPayload($document),
        ], 201);
    }

    /** POST /driver/vehicle: the tricycle and its MTOP franchise. */
    public function registerVehicle(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->editableProfile($user);
        // One active tricycle per driver: saving again updates it.
        $vehicle = $user->vehicles()->where('is_active', true)->latest()->first();

        // Compare plates in one canonical form (123-ABC) so spacing cannot dodge the uniqueness check.
        if (is_string($request->input('plate_number')) && $plate = ValidYellowPlateFormat::normalize($request->input('plate_number'))) {
            $request->merge(['plate_number' => $plate]);
        }
        $minMtopExpiry = now()->addDays(self::MTOP_MIN_VALID_DAYS)->toDateString();

        $data = $request->validate([
            'plate_number' => ['required', 'string', 'max:20', new ValidYellowPlateFormat,
                Rule::unique('vehicles', 'plate_number')->where('is_delete', 0)->ignore($vehicle?->id)],
            'mtop_number' => ['required', 'string', 'max:50'],
            'mtop_expiration_date' => ['required', 'date', 'after:'.$minMtopExpiry],
            'make_model' => ['nullable', 'string', 'max:50'],
            'chassis_number' => ['required', 'string', 'max:50',
                Rule::unique('vehicles', 'chassis_number')->where('is_delete', 0)->ignore($vehicle?->id)],
            'engine_number' => ['required', 'string', 'max:50',
                Rule::unique('vehicles', 'engine_number')->where('is_delete', 0)->ignore($vehicle?->id)],
        ], [
            'plate_number.unique' => 'This plate number is already registered to another tricycle.',
            'chassis_number.unique' => 'This chassis number is already registered to another tricycle.',
            'engine_number.unique' => 'This engine number is already registered to another tricycle.',
            'mtop_expiration_date.after' => 'Your MTOP franchise must be valid for more than '.self::MTOP_MIN_VALID_DAYS.' days. Renew it first.',
        ]);

        $values = [
            'plate_number' => strtoupper(trim($data['plate_number'])),
            'mtop_number' => strtoupper(trim($data['mtop_number'])),
            'mtop_expiration_date' => $data['mtop_expiration_date'],
            'make_model' => $data['make_model'] ?? null,
            'chassis_number' => strtoupper(trim($data['chassis_number'])),
            'engine_number' => strtoupper(trim($data['engine_number'])),
        ];

        if ($vehicle) {
            $vehicle->update($values);
        } else {
            $vehicle = Vehicle::create($values + ['driver_id' => $user->id, 'is_active' => true]);
        }

        return response()->json([
            'message' => 'Tricycle saved.',
            'vehicle' => Arr::only($vehicle->toArray(), ['id', 'plate_number', 'mtop_number', 'mtop_expiration_date', 'make_model', 'chassis_number', 'engine_number']),
        ], $vehicle->wasRecentlyCreated ? 201 : 200);
    }

    /** POST /driver/submit: sends a complete application to the TODA president. */
    public function submit(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = $this->editableProfile($user);
        $progress = $this->progress($user);

        if ($progress['missing'] !== []) {
            return response()->json(['message' => 'Your application is not complete yet.', ...$progress], 422);
        }

        $profile->update(['verification_status' => 'SUBMITTED', 'rejection_reason' => null, 'rejected_at' => null]);

        return response()->json(['message' => 'Application sent. Your TODA president will review it.', ...$this->progress($user->fresh())]);
    }

    private function profileOf(User $user): DriverProfile
    {
        return $user->driverProfile ?? abort(404, 'No driver profile was found for this account.');
    }

    private function editableProfile(User $user): DriverProfile
    {
        $profile = $this->profileOf($user);
        if ($user->cannot('update', $profile)) {
            abort(403, in_array($profile->verification_status, self::UNDER_REVIEW, true)
                ? 'Your application is being reviewed. You can make changes if it is sent back.'
                : 'Your application is already approved. Contact your TODA president to change these details.');
        }

        return $profile;
    }

    private function progress(User $user): array
    {
        $profile = $user->driverProfile;
        $membership = $user->todaMemberships()->with('toda:id,name,code')->latest()->first();
        $vehicle = $user->vehicles()->where('is_active', true)->latest()->first();
        $documents = DriverDocument::where('driver_id', $user->id)->latest()->get()->unique('document_type')->values();
        $kycVerified = KycVerification::where('user_id', $user->id)->where('status', 'VERIFIED')->exists();

        $gates = [
            'profile' => (bool) ($profile?->license_number && $profile->license_expiration_date && $membership),
            'kyc' => $kycVerified,
            'documents' => array_diff(self::REQUIRED_DOCUMENTS, $documents->pluck('document_type')->all()) === [],
            'vehicle' => (bool) $vehicle,
        ];
        $labels = ['profile' => 'personal details and TODA', 'kyc' => 'selfie and ID check', 'documents' => 'required documents', 'vehicle' => 'tricycle details'];

        return [
            'verification_status' => $profile?->verification_status,
            'rejection_reason' => $profile?->rejection_reason,
            'gates' => $gates,
            'missing' => array_values(array_map(fn ($g) => $labels[$g], array_keys(array_filter($gates, fn ($done) => ! $done)))),
            'missing_documents' => array_values(array_diff(self::REQUIRED_DOCUMENTS, $documents->pluck('document_type')->all())),
            'toda' => $membership ? [
                'toda_id' => $membership->toda_id, 'name' => $membership->toda?->name,
                'requested_body_number' => $membership->body_number, 'endorsed' => (bool) $membership->endorsed_at,
            ] : null,
            'documents' => $documents->map(fn ($d) => $this->documentPayload($d))->all(),
            'vehicle' => $vehicle ? Arr::only($vehicle->toArray(), ['id', 'plate_number', 'mtop_number', 'mtop_expiration_date', 'make_model']) : null,
        ];
    }

    /** Never includes the vault key or a URL. */
    private function documentPayload(DriverDocument $document): array
    {
        return [
            'id' => $document->id,
            'document_type' => $document->document_type,
            'expiration_date' => $document->expiration_date?->toDateString(),
            'is_verified' => $document->is_verified,
            'uploaded_at' => $document->created_at,
        ];
    }
}
