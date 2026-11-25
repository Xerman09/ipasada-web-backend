<?php

namespace App\Contracts;

use App\Exceptions\KycProviderException;
use Illuminate\Http\UploadedFile;

/**
 * Third-party eKYC vendor (Innovatrics, Smile Identity, AWS Rekognition...).
 * One call checks liveness, matches the selfie to the ID photo and reads the ID.
 */
interface KycProvider
{
    /**
     * @param  string|null  $expectedIdNumber  ID number the user gave at sign-up, when known.
     * @return array{
     *     liveness_score: float,
     *     face_match_score: float,
     *     ocr: array{id_number?: ?string, full_name?: ?string, license_type?: ?string, restriction_codes?: list<string>, expiration_date?: ?string}
     * } Scores are percentages from 0 to 100.
     *
     * @throws KycProviderException when the vendor cannot be reached or rejects the request.
     */
    public function verify(UploadedFile $selfie, UploadedFile $idImage, string $idType, ?string $expectedIdNumber = null): array;

    /**
     * Compares a live selfie with a reference photo (the pre-shift check at the terminal).
     *
     * @param  string  $selfie  raw image bytes
     * @param  string  $reference  raw image bytes of the stored photo
     * @return float similarity from 0 to 100
     *
     * @throws KycProviderException
     */
    public function compareFaces(string $selfie, string $reference): float;
}
