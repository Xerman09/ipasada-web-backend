<?php

namespace App\Services\Fare;

/**
 * One passenger's fare, with every step shown so receipts and disputes can be explained.
 * Amounts are pesos rounded to centavos; total = gross - discount exactly.
 */
final class FareQuote
{
    public function __construct(
        public readonly string $todaId,
        public readonly string $tripType,
        public readonly float $distanceMeters,
        public readonly float $baseFare,
        public readonly int $baseDistanceMeters,
        public readonly float $excessKm,
        public readonly float $excessFare,
        public readonly float $peakMultiplier,
        public readonly float $peakSurcharge,
        public readonly float $nightDifferential,
        public readonly float $grossFare,
        public readonly string $discountType,
        public readonly float $discountAmount,
        public readonly float $total,
    ) {}

    public function toArray(): array
    {
        return [
            'trip_type' => $this->tripType,
            'distance_meters' => (int) round($this->distanceMeters),
            'base_fare' => $this->baseFare,
            'base_distance_meters' => $this->baseDistanceMeters,
            'excess_km' => round($this->excessKm, 3),
            'excess_fare' => $this->excessFare,
            'peak_multiplier' => $this->peakMultiplier,
            'peak_surcharge' => $this->peakSurcharge,
            'night_differential' => $this->nightDifferential,
            'gross_fare' => $this->grossFare,
            'discount_type' => $this->discountType,
            'discount_amount' => $this->discountAmount,
            'total' => $this->total,
        ];
    }
}
