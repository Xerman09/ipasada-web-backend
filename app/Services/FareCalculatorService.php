<?php

namespace App\Services;

use App\Exceptions\FareUnavailableException;
use App\Models\Booking;
use App\Models\FareRule;
use App\Models\PeakHourSchedule;
use App\Models\User;
use App\Services\Fare\FareQuote;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Fare engine (Task 5.1).
 *
 *   base fare            within base_distance_meters
 * + excess              (distance - base distance) in km x per_km_rate (fractions of a km count)
 * x peak multiplier     when $time is inside an active peak_hour_schedules window of the TODA
 * + night differential  22:00 to 05:00
 * = gross fare
 * - 20% statutory discount (RA 9994 senior, RA 10754 PWD, RA 11314 student) when the
 *   passenger's discount ID is verified
 * = total
 *
 * Isolated distance rule: every fare, WERIDE (shared) included, is computed only from
 * that passenger's own pickup-to-dropoff spherical distance. Nothing here accepts a
 * trip, a route or another passenger, so a combined route distance can never be used.
 */
class FareCalculatorService
{
    public const STATUTORY_DISCOUNT_RATE = 0.20;

    public const NIGHT_STARTS = '22:00:00';

    public const NIGHT_ENDS = '05:00:00';

    /** Fares are set in the TODA's local time. */
    public const TIMEZONE = 'Asia/Manila';

    /**
     * @param  User|null  $passenger  when given, a verified discount ID earns the 20% statutory discount
     *
     * @throws FareUnavailableException
     */
    public function calculateFare(string $todaId, string $tripType, Point $pickup, Point $dropoff, CarbonInterface $time, ?User $passenger = null): FareQuote
    {
        // En-route shared rides (WERIDE_SHARED) are priced with the TODA's shared (WERIDE) fare.
        $ruleType = $tripType === 'WERIDE_SHARED' ? 'WERIDE' : $tripType;
        $rule = FareRule::where('toda_id', $todaId)->where('trip_type', $ruleType)->where('is_active', true)->latest()->first()
            ?? throw new FareUnavailableException("This TODA has no active {$tripType} fare yet.");

        $local = Carbon::instance($time)->setTimezone(self::TIMEZONE);
        $distance = $this->distanceMeters($pickup, $dropoff);

        $base = (float) $rule->base_fare;
        $excessKm = max(0, $distance - $rule->base_distance_meters) / 1000;
        $excessFare = $this->money($excessKm * (float) $rule->per_km_rate);
        $fare = $base + $excessFare;

        $multiplier = $this->peakMultiplier($todaId, $local);
        $peakSurcharge = $this->money($fare * ($multiplier - 1));
        $fare += $peakSurcharge;

        $night = $this->isNight($local) ? (float) $rule->night_differential_fee : 0.0;
        $gross = $this->money($fare + $night);

        $discountType = $this->discountTypeFor($passenger);
        $discount = $discountType === 'NONE' ? 0.0 : $this->money($gross * self::STATUTORY_DISCOUNT_RATE);

        return new FareQuote(
            todaId: $todaId,
            tripType: $tripType,
            distanceMeters: $distance,
            baseFare: $base,
            baseDistanceMeters: $rule->base_distance_meters,
            excessKm: $excessKm,
            excessFare: $excessFare,
            peakMultiplier: $multiplier,
            peakSurcharge: $peakSurcharge,
            nightDifferential: $night,
            grossFare: $gross,
            discountType: $discountType,
            discountAmount: $discount,
            total: $this->money($gross - $discount),
        );
    }

    /**
     * Prices one booking from its own pickup and dropoff only and stores calculated_fare,
     * discount_type and discount_amount_applied on it.
     */
    public function priceBooking(Booking $booking, string $todaId, ?CarbonInterface $time = null): FareQuote
    {
        $quote = $this->calculateFare(
            $todaId,
            $booking->trip_type,
            $booking->pickup_location,
            $booking->dropoff_location,
            $time ?? now(),
            $booking->passenger,
        );

        $booking->update([
            'calculated_fare' => $quote->total,
            'discount_type' => $quote->discountType,
            'discount_amount_applied' => $quote->discountAmount,
        ]);

        return $quote;
    }

    /** Spherical distance in metres between two points (MySQL ST_Distance_Sphere). */
    public function distanceMeters(Point $from, Point $to): float
    {
        $row = DB::selectOne(
            'SELECT ST_Distance_Sphere(ST_SRID(Point(?, ?), 4326), ST_SRID(Point(?, ?), 4326)) AS meters',
            [$from->longitude, $from->latitude, $to->longitude, $to->latitude],
        );

        return (float) $row->meters;
    }

    /**
     * Highest multiplier among active windows containing $local. A window whose end is
     * earlier than its start runs past midnight into the next day.
     */
    public function peakMultiplier(string $todaId, CarbonInterface $local): float
    {
        $clock = $local->format('H:i:s');
        $today = (int) $local->dayOfWeek;
        $yesterday = ($today + 6) % 7;

        $multipliers = PeakHourSchedule::where('toda_id', $todaId)->where('is_active', true)
            ->whereIn('day_of_week', [$today, $yesterday])->get()
            ->filter(function (PeakHourSchedule $p) use ($clock, $today, $yesterday) {
                $start = $p->start_time;
                $end = $p->end_time;
                if ($start <= $end) {
                    return $p->day_of_week === $today && $clock >= $start && $clock < $end;
                }

                // Overnight window: the evening part today, or the early-morning tail from yesterday.
                return ($p->day_of_week === $today && $clock >= $start)
                    || ($p->day_of_week === $yesterday && $clock < $end);
            })
            ->map(fn (PeakHourSchedule $p) => (float) $p->multiplier);

        return $multipliers->isEmpty() ? 1.0 : max(1.0, $multipliers->max());
    }

    public function isNight(CarbonInterface $local): bool
    {
        $clock = $local->format('H:i:s');

        return $clock >= self::NIGHT_STARTS || $clock < self::NIGHT_ENDS;
    }

    /** SENIOR, PWD or STUDENT when the passenger's discount ID is verified and not expired, otherwise NONE. */
    private function discountTypeFor(?User $passenger): string
    {
        $profile = $passenger?->passengerProfile;

        return $profile && $profile->discount_id_verified && in_array($profile->discount_type, ['SENIOR', 'PWD', 'STUDENT'], true)
            && (! $profile->discount_expires_on || $profile->discount_expires_on->copy()->endOfDay()->isFuture())
            ? $profile->discount_type
            : 'NONE';
    }

    private function money(float $amount): float
    {
        return round($amount + 1e-9, 2);
    }
}
