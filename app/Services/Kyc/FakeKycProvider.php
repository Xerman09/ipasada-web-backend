<?php

namespace App\Services\Kyc;

use App\Contracts\KycProvider;
use Illuminate\Http\UploadedFile;

/**
 * Local and testing stand-in for the eKYC vendor. It always passes: a professional
 * license with restriction A1, echoing the ID number the user signed up with.
 */
class FakeKycProvider implements KycProvider
{
    public function verify(UploadedFile $selfie, UploadedFile $idImage, string $idType, ?string $expectedIdNumber = null): array
    {
        return [
            'liveness_score' => 98.7,
            'face_match_score' => 96.4,
            'ocr' => [
                'id_number' => $expectedIdNumber ?? 'FAKE-'.strtoupper(substr(sha1_file($idImage->getRealPath()), 0, 10)),
                'full_name' => null,
                'license_type' => $idType === 'LTO_DRIVERS_LICENSE' ? 'PROFESSIONAL' : null,
                'restriction_codes' => $idType === 'LTO_DRIVERS_LICENSE' ? ['A', 'A1', 'B'] : [],
                'expiration_date' => now()->addYears(3)->toDateString(),
            ],
        ];
    }

    public function compareFaces(string $selfie, string $reference): float
    {
        return 95.8;
    }
}
