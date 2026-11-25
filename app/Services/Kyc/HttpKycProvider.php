<?php

namespace App\Services\Kyc;

use App\Contracts\KycProvider;
use App\Exceptions\KycProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/**
 * Production eKYC adapter. Posts both images to the vendor endpoint (KYC_API_URL)
 * and expects JSON shaped like KycProvider::verify() returns. Point KYC_API_URL at
 * the chosen vendor, or at a small gateway that maps the vendor's response to this shape.
 */
class HttpKycProvider implements KycProvider
{
    public function __construct(private readonly string $url, private readonly string $key) {}

    public function verify(UploadedFile $selfie, UploadedFile $idImage, string $idType, ?string $expectedIdNumber = null): array
    {
        try {
            $response = Http::withToken($this->key)->acceptJson()->timeout(30)
                ->attach('selfie', $selfie->get(), 'selfie.'.$selfie->extension())
                ->attach('id_image', $idImage->get(), 'id.'.$idImage->extension())
                ->post($this->url, array_filter([
                    'id_type' => $idType,
                    'id_number' => $expectedIdNumber,
                    'liveness_standard' => 'ISO_30107_3',
                ]));
        } catch (ConnectionException $e) {
            throw new KycProviderException('eKYC vendor unreachable: '.$e->getMessage(), previous: $e);
        }

        if ($response->failed() || ! is_numeric($response->json('liveness_score'))) {
            throw new KycProviderException('eKYC vendor returned HTTP '.$response->status());
        }

        return [
            'liveness_score' => (float) $response->json('liveness_score'),
            'face_match_score' => (float) $response->json('face_match_score', 0),
            'ocr' => (array) $response->json('ocr', []),
        ];
    }
}
