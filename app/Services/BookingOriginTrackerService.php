<?php

namespace App\Services;

use App\Contracts\ReverseGeocoder;
use App\Exceptions\BookingOriginException;
use App\Exceptions\PaymentUpgradeRequiredException;
use App\Models\Booking;
use App\Models\User;
use App\Services\Origin\OriginAssessment;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Booking origin tracker and risk score (Task 5.3), and the Tier 2 / digital
 * payment requirement for riskier cash bookings (Task 5.4).
 *
 * Compares the booker's real device GPS with the requested pickup, records the
 * origin area, and scores the booking from 0 to 100:
 *   pickup more than 100 m from the booker  +20  (more than 300 m: +50 instead)
 *   booked between 21:00 and 05:00          +20
 *   passenger has fewer than 3 completed trips  +20
 */
class BookingOriginTrackerService
{
    public const MAX_GPS_ACCURACY_METERS = 50;

    public const OFFSET_WARN_METERS = 100;

    public const OFFSET_HIGH_METERS = 300;

    public const NEW_ACCOUNT_TRIPS = 3;

    public const RISK_NIGHT_STARTS = '21:00:00';

    public const RISK_NIGHT_ENDS = '05:00:00';

    /** Phase 45.5: Pitaka replaced WALLET_CREDIT, which was never paid by anything. */
    public const PAYMENT_METHODS = ['CASH', 'GCASH', 'MAYA', 'PITAKA'];

    /**
     * Pre-payment that satisfies the Task 5.4 requirement. A Pitaka ride is prepaid too: its fare
     * is held when the booking is made, and the booking is refused if it cannot be.
     */
    public const DIGITAL_PREPAYMENT = ['GCASH', 'MAYA', 'PITAKA'];

    public const UPGRADE_RISK_SCORE = 60;

    public const UPGRADE_MIN_COMPLETED_TRIPS = 2;

    public function __construct(private readonly ReverseGeocoder $geocoder) {}

    /**
     * @param  Point  $bookerGps  the booker's actual device location
     * @param  float  $gpsAccuracyMeters  the device's reported horizontal accuracy
     *
     * @throws BookingOriginException
     */
    public function assess(User $passenger, Point $pickup, Point $bookerGps, float $gpsAccuracyMeters, bool $isMockGps, ?CarbonInterface $time = null): OriginAssessment
    {
        if ($isMockGps) {
            throw new BookingOriginException(BookingOriginException::MOCK_GPS, 'Turn off mock location apps to book a ride.');
        }
        if ($gpsAccuracyMeters > self::MAX_GPS_ACCURACY_METERS) {
            throw new BookingOriginException(BookingOriginException::LOW_ACCURACY, sprintf(
                'Your location is only accurate to %d m. Move to an open area or turn on precise location, then try again (needs %d m or better).',
                (int) round($gpsAccuracyMeters), self::MAX_GPS_ACCURACY_METERS,
            ));
        }

        $offset = $this->distanceMeters($bookerGps, $pickup);
        $local = Carbon::instance($time ?? now())->setTimezone(FareCalculatorService::TIMEZONE);
        $clock = $local->format('H:i:s');
        $isNight = $clock >= self::RISK_NIGHT_STARTS || $clock < self::RISK_NIGHT_ENDS;
        $completed = Booking::where('passenger_id', $passenger->id)->where('status', 'COMPLETED')->count();

        $factors = [];
        if ($offset > self::OFFSET_HIGH_METERS) {
            $factors[] = ['factor' => 'PICKUP_FAR_FROM_BOOKER', 'points' => 50, 'detail' => sprintf('Pickup is %d m from the booker (over %d m).', (int) round($offset), self::OFFSET_HIGH_METERS)];
        } elseif ($offset > self::OFFSET_WARN_METERS) {
            $factors[] = ['factor' => 'PICKUP_AWAY_FROM_BOOKER', 'points' => 20, 'detail' => sprintf('Pickup is %d m from the booker (over %d m).', (int) round($offset), self::OFFSET_WARN_METERS)];
        }
        if ($isNight) {
            $factors[] = ['factor' => 'NIGHT_BOOKING', 'points' => 20, 'detail' => 'Booked between 9 PM and 5 AM.'];
        }
        if ($completed < self::NEW_ACCOUNT_TRIPS) {
            $factors[] = ['factor' => 'NEW_ACCOUNT', 'points' => 20, 'detail' => "Only {$completed} completed trip(s) so far."];
        }

        // The origin area is where the passenger will be picked up.
        $area = $this->geocoder->lookup($pickup);

        return new OriginAssessment(
            pickupOffsetMeters: $offset,
            barangay: $area['barangay'] ?? null,
            municipality: $area['municipality'] ?? null,
            province: $area['province'] ?? null,
            riskScore: min(100, array_sum(array_column($factors, 'points'))),
            riskFactors: $factors,
            isNightBooking: $isNight,
            completedTrips: $completed,
        );
    }

    /**
     * Task 5.4: a Tier 1 passenger who is not pre-paying with GCash or Maya may not book when
     *   - the risk score is 60 or more, or
     *   - the pickup is more than 300 m from them, or
     *   - it is 21:00-05:00, or
     *   - they pay CASH and have fewer than 2 completed trips.
     * Tier 2 (eKYC verified) passengers, and anyone pre-paying with GCash or Maya, may.
     *
     * @return list<array{trigger: string, detail: string}> why the upgrade is needed; empty when it is not
     */
    public function upgradeTriggers(User $passenger, OriginAssessment $assessment, string $paymentMethod): array
    {
        if (! in_array($paymentMethod, self::PAYMENT_METHODS, true)) {
            throw new \InvalidArgumentException("Unknown payment method {$paymentMethod}.");
        }

        $tier = $passenger->passengerProfile?->kyc_tier ?? 'TIER_1_BASIC';
        if ($tier === 'TIER_2_VERIFIED' || in_array($paymentMethod, self::DIGITAL_PREPAYMENT, true)) {
            return [];
        }

        $triggers = [];
        if ($assessment->riskScore >= self::UPGRADE_RISK_SCORE) {
            $triggers[] = ['trigger' => 'HIGH_RISK_SCORE', 'detail' => "Risk score {$assessment->riskScore} of 100."];
        }
        if ($assessment->pickupOffsetMeters > self::OFFSET_HIGH_METERS) {
            $triggers[] = ['trigger' => 'PICKUP_FAR_FROM_BOOKER', 'detail' => sprintf('Pickup is %d m from you.', (int) round($assessment->pickupOffsetMeters))];
        }
        if ($assessment->isNightBooking) {
            $triggers[] = ['trigger' => 'NIGHT_BOOKING', 'detail' => 'Rides between 9 PM and 5 AM.'];
        }
        if ($paymentMethod === 'CASH' && $assessment->completedTrips < self::UPGRADE_MIN_COMPLETED_TRIPS) {
            $triggers[] = ['trigger' => 'NEW_CASH_PASSENGER', 'detail' => 'Cash rides need '.self::UPGRADE_MIN_COMPLETED_TRIPS.' completed trips first.'];
        }

        return $triggers;
    }

    /** @throws PaymentUpgradeRequiredException */
    public function enforcePaymentRequirement(User $passenger, OriginAssessment $assessment, string $paymentMethod): void
    {
        $triggers = $this->upgradeTriggers($passenger, $assessment, $paymentMethod);
        if ($triggers !== []) {
            throw new PaymentUpgradeRequiredException($triggers, $assessment->riskScore);
        }
    }

    /** Stores the assessment on the booking. */
    public function applyToBooking(Booking $booking, OriginAssessment $assessment): void
    {
        $booking->update([
            'pickup_distance_offset_meters' => round($assessment->pickupOffsetMeters, 2),
            'origin_barangay' => $assessment->barangay,
            'origin_municipality' => $assessment->municipality,
            'origin_province' => $assessment->province,
            'origin_risk_score' => $assessment->riskScore,
        ]);
    }

    /** Metres between two points (MySQL ST_Distance_Sphere). */
    public function distanceMeters(Point $from, Point $to): float
    {
        $row = DB::selectOne(
            'SELECT ST_Distance_Sphere(ST_SRID(Point(?, ?), 4326), ST_SRID(Point(?, ?), 4326)) AS meters',
            [$from->longitude, $from->latitude, $to->longitude, $to->latitude],
        );

        return (float) $row->meters;
    }
}
