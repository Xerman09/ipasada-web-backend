<?php

namespace App\Services;

use App\Contracts\KycProvider;
use App\Enums\UserRole;
use App\Exceptions\KycProviderException;
use App\Models\IdentityBlacklist;
use App\Models\KycVerification;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * eKYC (Task 2.4): ISO 30107-3 active liveness, selfie-to-ID face match and ID OCR.
 * Drivers must show an LTO professional license with restriction A1 (legacy 1).
 * Images are sent to the vendor and never stored; only scores and a hash of the ID number are kept.
 */
class KycVerificationService
{
    public const LIVENESS_THRESHOLD = 95.0;

    public const FACE_MATCH_THRESHOLD = 90.0;

    public const DRIVER_ID_TYPE = 'LTO_DRIVERS_LICENSE';

    public const PASSENGER_ID_TYPES = ['LTO_DRIVERS_LICENSE', 'PHILSYS_NATIONAL_ID', 'PASSPORT', 'UMID', 'POSTAL_ID'];

    /** Tricycle (L-category) restriction: A1 under the 2021 LTO codes, 1 on older cards. */
    public const TRICYCLE_RESTRICTION_CODES = ['A1', '1'];

    public function __construct(private readonly KycProvider $provider) {}

    /** @return list<string> */
    public static function allowedIdTypes(User $user): array
    {
        return $user->hasRole(UserRole::DRIVER) ? [self::DRIVER_ID_TYPE] : self::PASSENGER_ID_TYPES;
    }

    /**
     * Runs the check and records the outcome. A passenger who passes moves to TIER_2_VERIFIED.
     *
     * @throws KycProviderException
     */
    public function verify(User $user, UploadedFile $selfie, UploadedFile $idImage, string $idType): KycVerification
    {
        $isDriver = $user->hasRole(UserRole::DRIVER);
        $expectedIdNumber = $isDriver ? $user->driverProfile?->license_number : null;

        $result = $this->provider->verify($selfie, $idImage, $idType, $expectedIdNumber);
        $ocr = $result['ocr'];
        $liveness = round((float) $result['liveness_score'], 2);
        $faceMatch = round((float) $result['face_match_score'], 2);
        $idNumber = self::normalize($ocr['id_number'] ?? null);
        $idHash = $idNumber ? IdentityBlacklist::hashIdentifier($idNumber) : null;

        $reasons = [];
        if ($liveness < self::LIVENESS_THRESHOLD) {
            $reasons[] = "The liveness check scored {$liveness}%. It must be at least ".self::LIVENESS_THRESHOLD.'%. Retake the selfie in good light, facing the camera.';
        }
        if ($faceMatch < self::FACE_MATCH_THRESHOLD) {
            $reasons[] = 'Your selfie does not match the photo on your ID.';
        }
        if (! $idNumber) {
            $reasons[] = 'We could not read the ID number. Retake the ID photo without glare or blur.';
        }
        if (! empty($ocr['expiration_date']) && Carbon::parse($ocr['expiration_date'])->isPast()) {
            $reasons[] = 'This ID has expired.';
        }
        if ($isDriver) {
            $reasons = [...$reasons, ...$this->driverLicenseProblems($ocr, $idNumber, $expectedIdNumber)];
        }
        if ($idHash && $this->isBlacklisted($idHash)) {
            $reasons[] = 'This ID cannot be used on iTrike. Contact iTrike support.';
        } elseif ($idHash && $this->usedByAnotherAccount($user, $idHash)) {
            $reasons[] = 'This ID was already used to verify another iTrike account.';
        }

        $passed = $reasons === [];

        return DB::transaction(function () use ($user, $passed, $liveness, $faceMatch, $idType, $idHash, $idNumber, $ocr, $reasons) {
            $record = KycVerification::create([
                'user_id' => $user->id,
                'status' => $passed ? 'VERIFIED' : 'REJECTED',
                'liveness_score' => $liveness,
                'id_type' => $idType,
                'id_number_hash' => $idHash,
                // Data minimisation: no images and no full ID number.
                'ocr_data' => [
                    'id_number_last4' => $idNumber ? substr($idNumber, -4) : null,
                    'license_type' => isset($ocr['license_type']) ? strtoupper($ocr['license_type']) : null,
                    'restriction_codes' => self::restrictionCodes($ocr),
                    'expiration_date' => $ocr['expiration_date'] ?? null,
                    'face_match_score' => $faceMatch,
                ],
                'rejection_reason' => $passed ? null : implode("\n", $reasons),
            ]);

            if ($passed && $user->hasRole(UserRole::PASSENGER)) {
                $user->passengerProfile()->firstOrCreate([])->update(['kyc_tier' => 'TIER_2_VERIFIED']);
            }

            return $record;
        });
    }

    /** @return list<string> */
    private function driverLicenseProblems(array $ocr, ?string $idNumber, ?string $expectedIdNumber): array
    {
        $problems = [];
        if (strtoupper((string) ($ocr['license_type'] ?? '')) !== 'PROFESSIONAL') {
            $problems[] = 'Tricycle drivers need a professional driver\'s license.';
        }
        if (! array_intersect(self::restrictionCodes($ocr), self::TRICYCLE_RESTRICTION_CODES)) {
            $problems[] = 'Your license needs restriction code A1 (or 1 on older licenses) to drive a tricycle.';
        }
        if ($idNumber && $expectedIdNumber && $idNumber !== self::normalize($expectedIdNumber)) {
            $problems[] = 'The license in the photo is not the one you signed up with.';
        }

        return $problems;
    }

    private function isBlacklisted(string $idHash): bool
    {
        return IdentityBlacklist::where('license_number_hash', $idHash)->orWhere('national_id_hash', $idHash)->exists();
    }

    private function usedByAnotherAccount(User $user, string $idHash): bool
    {
        return KycVerification::where('id_number_hash', $idHash)->where('status', 'VERIFIED')
            ->where('user_id', '!=', $user->id)->exists();
    }

    /** Accepts a list or a string such as "A, A1, B" and returns clean uppercase codes. */
    private static function restrictionCodes(array $ocr): array
    {
        $raw = $ocr['restriction_codes'] ?? [];
        $codes = is_array($raw) ? $raw : preg_split('/[\s,;\/]+/', (string) $raw);

        return array_values(array_unique(array_filter(array_map(fn ($code) => strtoupper(trim((string) $code)), $codes))));
    }

    /** Same normalisation as IdentityBlacklist::hashIdentifier: uppercase letters and digits only. */
    private static function normalize(?string $value): ?string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $value));

        return $clean === '' ? null : $clean;
    }
}
