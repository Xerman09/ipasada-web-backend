<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Exceptions\KycProviderException;
use App\Http\Controllers\Controller;
use App\Models\KycVerification;
use App\Services\KycVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/** eKYC for passengers (Tier 2) and drivers (license check before vetting). */
class KycController extends Controller
{
    public function __construct(private readonly KycVerificationService $kyc) {}

    /** POST /kyc/verify (multipart: selfie, id_image, id_type) */
    public function verify(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'selfie' => ['required', 'image', 'mimes:jpeg,jpg,png', 'max:5120'],
            'id_image' => ['required', 'image', 'mimes:jpeg,jpg,png', 'max:5120'],
            'id_type' => ['required', Rule::in(KycVerificationService::allowedIdTypes($user))],
        ], [
            'id_type.in' => $user->hasRole(UserRole::DRIVER)
                ? 'Drivers verify with their LTO driver\'s license.'
                : 'Choose a supported ID: driver\'s license, PhilSys national ID, passport, UMID or postal ID.',
        ]);

        if (KycVerification::where('user_id', $user->id)->where('status', 'VERIFIED')->exists()) {
            return response()->json(['message' => 'Your identity is already verified.'], 409);
        }

        try {
            $record = $this->kyc->verify($user, $request->file('selfie'), $request->file('id_image'), $data['id_type']);
        } catch (KycProviderException $e) {
            Log::warning('eKYC vendor failure', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Identity checks are unavailable right now. Try again in a few minutes.'], 503);
        }

        $verified = $record->status === 'VERIFIED';

        return response()->json([
            'message' => $verified ? 'Your identity is verified.' : 'We could not verify your identity.',
            ...$this->payload($record, $user),
        ], $verified ? 201 : 422);
    }

    /** GET /kyc/status: the latest attempt, if any. */
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        $record = KycVerification::where('user_id', $user->id)->latest()->first();

        return response()->json($record ? $this->payload($record, $user) : ['status' => 'NOT_SUBMITTED', 'kyc_tier' => $user->passengerProfile?->kyc_tier]);
    }

    private function payload(KycVerification $record, $user): array
    {
        return [
            'id' => $record->id,
            'status' => $record->status,
            'liveness_score' => (float) $record->liveness_score,
            'id_type' => $record->id_type,
            'reasons' => $record->rejection_reason ? explode("\n", $record->rejection_reason) : [],
            'kyc_tier' => $user->passengerProfile()->value('kyc_tier'),
            'submitted_at' => $record->created_at,
        ];
    }
}
