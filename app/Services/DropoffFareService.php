<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\FareRule;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\TripLocationTrack;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Phase 39.4: the fare of a text booking to a place iPasada does not know is set by the driver at
 * drop-off. It may not be more than the fare for the distance actually driven, from the trip's
 * GPS trail (or a straight line from the pickup when the trail is thin), priced with the town's
 * fare ordinance, or the TODA's own fare when the town has none, plus MARGIN_PESOS for rounding.
 * The rider is texted the final fare.
 */
class DropoffFareService
{
    /** Pesos over the computed fare the driver may round up to. */
    public const MARGIN_PESOS = 5;

    public function __construct(
        private readonly FareCalculatorService $fares,
        private readonly FareOrdinanceService $ordinances,
        private readonly SmsService $sms,
        private readonly ActivityLoggerService $logger,
    ) {}

    public function needsFare(Booking $booking): bool
    {
        return (bool) $booking->fare_at_dropoff && $booking->fare_set_at === null;
    }

    /** Steps shorter than this between GPS points are parking jitter, not driving. */
    public const JITTER_METERS = 10;

    /**
     * The most the driver may charge if the rider gets off at $at, at time $until (default now).
     * Without $at, the trip's last GPS point up to $until is used for the straight line, so a
     * thin trail (tracking off or minimised) still gets a fair cap.
     *
     * @return array{max: float, distance_km: float, from_gps: bool}
     */
    public function limit(Booking $booking, ?Point $at = null, ?CarbonInterface $until = null): array
    {
        $until ??= now();
        $gps = $this->trailMeters($booking, $until);
        $at ??= $booking->trip_id ? TripLocationTrack::where('trip_id', $booking->trip_id)->where('recorded_at', '<=', $until)->latest('recorded_at')->value('location') : null;
        $straight = $at instanceof Point ? $this->fares->distanceMeters($booking->pickup_location, $at) : 0.0;
        $meters = max($gps, $straight);
        $todaId = (string) ($booking->toda_id ?? Trip::whereKey($booking->trip_id)->value('toda_id'));
        $fare = $this->fareFor($todaId, $meters);

        return ['max' => (float) ceil($fare + self::MARGIN_PESOS), 'distance_km' => round($meters / 1000, 1), 'from_gps' => $gps >= $straight && $gps > 0];
    }

    /**
     * Sets the fare the driver entered. Throws \DomainException above the limit.
     *
     * @return array{fare: float, max: float, distance_km: float}
     */
    public function setFare(Booking $booking, float $fare, ?Point $at = null, ?CarbonInterface $until = null): array
    {
        $limit = $this->limit($booking, $at, $until);
        if ($fare > $limit['max']) {
            throw new \DomainException('The most you can charge for '.$limit['distance_km'].' km is ₱'.number_format($limit['max'], 0).' (the fare ordinance).');
        }
        $fare = round($fare, 2);
        DB::transaction(function () use ($booking, $fare, $limit) {
            $booking->update(['calculated_fare' => $fare, 'fare_ceiling' => $limit['max'], 'fare_set_at' => now()]);
            $booking->payments()->where('status', 'PENDING')->update(['amount' => $fare]);
        });
        $this->logger->log('dropoff_fare_set', $booking, null, ['fare' => $fare, 'max' => $limit['max'], 'distance_km' => $limit['distance_km']]);
        if ($booking->contact_phone) {
            rescue(fn () => $this->sms->send($booking->contact_phone, 'iPasada: Your fare is ₱'.number_format($fare, 0)." for {$limit['distance_km']} km. "
                .'The most allowed for this distance is ₱'.number_format($limit['max'], 0).'. Salamat po!'), report: false);
        }

        return ['fare' => $fare] + $limit;
    }

    /** Metres along the trip's GPS trail while this rider was on board (up to the drop-off time). */
    private function trailMeters(Booking $booking, CarbonInterface $until): float
    {
        if (! $booking->trip_id || ! $booking->boarded_at) {
            return 0.0;
        }
        $points = TripLocationTrack::where('trip_id', $booking->trip_id)->whereBetween('recorded_at', [Carbon::parse($booking->boarded_at), $until])
            ->orderBy('recorded_at')->pluck('location');
        $meters = 0.0;
        $last = $points->first();
        foreach ($points->slice(1) as $p) {
            $step = $this->haversine($last, $p);
            if ($step >= self::JITTER_METERS) {
                $meters += $step;
                $last = $p;
            }
        }

        return $meters;
    }

    private function haversine(Point $a, Point $b): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($b->latitude - $a->latitude);
        $dLng = deg2rad($b->longitude - $a->longitude);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a->latitude)) * cos(deg2rad($b->latitude)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($h)));
    }

    /** The fare for a distance: the town's ordinance when there is one, else the TODA's own fare. */
    private function fareFor(string $todaId, float $meters): float
    {
        $town = Toda::whereKey($todaId)->value('lgu_municipality');
        $ord = $town ? $this->ordinances->current($town, 'IRIDE') : null;
        $rule = $ord ?? FareRule::where('toda_id', $todaId)->where('trip_type', 'IRIDE')->where('is_active', true)->latest()->first();
        if (! $rule) {
            return 0.0;
        }
        $local = now()->timezone(FareCalculatorService::TIMEZONE);
        $fare = (float) $rule->base_fare + max(0, $meters - $rule->base_distance_meters) / 1000 * (float) $rule->per_km_rate;
        $peak = $this->fares->peakMultiplier($todaId, $local);
        if ($ord) {
            $peak = min($peak, (float) $ord->max_peak_multiplier);
        }

        return $fare * $peak + ($this->fares->isNight($local) ? (float) $rule->night_differential_fee : 0.0);
    }
}
