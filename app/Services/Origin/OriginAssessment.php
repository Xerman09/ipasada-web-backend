<?php

namespace App\Services\Origin;

/**
 * Result of the booking origin check: where the booker really is relative to the
 * requested pickup, the administrative area, and a 0-100 risk score with its reasons.
 */
final class OriginAssessment
{
    /** @param  list<array{factor: string, points: int, detail: string}>  $riskFactors */
    public function __construct(
        public readonly float $pickupOffsetMeters,
        public readonly ?string $barangay,
        public readonly ?string $municipality,
        public readonly ?string $province,
        public readonly int $riskScore,
        public readonly array $riskFactors,
        public readonly bool $isNightBooking,
        public readonly int $completedTrips,
    ) {}

    public function toArray(): array
    {
        return [
            'pickup_distance_offset_meters' => round($this->pickupOffsetMeters, 2),
            'origin_barangay' => $this->barangay,
            'origin_municipality' => $this->municipality,
            'origin_province' => $this->province,
            'origin_risk_score' => $this->riskScore,
            'risk_factors' => $this->riskFactors,
        ];
    }
}
