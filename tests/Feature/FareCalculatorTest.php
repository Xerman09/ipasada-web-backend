<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Exceptions\FareUnavailableException;
use App\Models\Booking;
use App\Models\FareRule;
use App\Models\PassengerProfile;
use App\Models\PeakHourSchedule;
use App\Models\Toda;
use App\Models\User;
use App\Services\FareCalculatorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/**
 * Fare rules used throughout (pesos):
 *   IRIDE  base 15.00 for the first 1,000 m, then 5.00/km, night fee 5.00
 *   WERIDE base 12.00 for the first 1,000 m, then 3.00/km, night fee 3.00
 *   Peak: Monday 07:00-09:00 x1.20 and Friday 22:30-01:30 (overnight) x1.50
 */
class FareCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 14.0697;

    private const LNG = 121.3253;

    private Toda $toda;

    private FareCalculatorService $fares;

    /** Monday 26 Jan 2026, 12:00 Manila: no peak, no night. */
    private Carbon $offPeak;

    protected function setUp(): void
    {
        parent::setUp();
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $this->toda = Toda::create([
            'name' => 'Fare TODA', 'code' => 'FARE-01', 'lgu_municipality' => 'Test',
            'boundary_polygon' => new Polygon([new LineString([$p(14.0, 121.2), $p(14.0, 121.4), $p(14.2, 121.4), $p(14.0, 121.2)], 4326)], 4326),
        ]);
        FareRule::create(['toda_id' => $this->toda->id, 'trip_type' => 'IRIDE', 'base_fare' => 15, 'base_distance_meters' => 1000, 'per_km_rate' => 5, 'night_differential_fee' => 5, 'is_active' => true]);
        FareRule::create(['toda_id' => $this->toda->id, 'trip_type' => 'WERIDE', 'base_fare' => 12, 'base_distance_meters' => 1000, 'per_km_rate' => 3, 'night_differential_fee' => 3, 'is_active' => true]);
        PeakHourSchedule::create(['toda_id' => $this->toda->id, 'day_of_week' => 1, 'start_time' => '07:00:00', 'end_time' => '09:00:00', 'multiplier' => 1.20, 'is_active' => true]);
        PeakHourSchedule::create(['toda_id' => $this->toda->id, 'day_of_week' => 5, 'start_time' => '22:30:00', 'end_time' => '01:30:00', 'multiplier' => 1.50, 'is_active' => true]);

        $this->fares = app(FareCalculatorService::class);
        $this->offPeak = Carbon::parse('2026-01-26 12:00:00', 'Asia/Manila');
    }

    /** A point $meters north of the base point (and optionally east). */
    private function at(float $north, float $east = 0): Point
    {
        return new Point(self::LAT + $north / 111_195, self::LNG + $east / (111_195 * cos(deg2rad(self::LAT))), 4326);
    }

    private function quote(float $meters, Carbon $time, string $type = 'IRIDE', ?User $passenger = null)
    {
        return $this->fares->calculateFare($this->toda->id, $type, $this->at(0), $this->at($meters), $time, $passenger);
    }

    private function passenger(string $discountType = 'NONE', bool $verified = false): User
    {
        static $n = 0;
        $user = User::create(['full_name' => 'Rider '.++$n, 'phone_number' => '+6390700000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $user->id, 'discount_type' => $discountType, 'discount_id_verified' => $verified]);

        return $user;
    }

    public function test_distance_uses_st_distance_sphere(): void
    {
        $this->assertEqualsWithDelta(2500, $this->fares->distanceMeters($this->at(0), $this->at(2500)), 1.0);
        $this->assertEqualsWithDelta(1000, $this->fares->distanceMeters($this->at(0), $this->at(0, 1000)), 1.0);
    }

    public function test_base_fare_within_the_base_distance(): void
    {
        $q = $this->quote(800, $this->offPeak);

        $this->assertSame(15.0, $q->total);
        $this->assertSame(0.0, $q->excessFare);
        $this->assertSame('NONE', $q->discountType);
    }

    public function test_excess_distance_is_charged_per_km_including_fractions(): void
    {
        // 3,400 m: 15.00 + 2.4 km x 5.00 = 27.00
        $q = $this->quote(3400, $this->offPeak);

        $this->assertEqualsWithDelta(2.4, $q->excessKm, 0.001);
        $this->assertSame(12.0, $q->excessFare);
        $this->assertSame(27.0, $q->total);
    }

    public function test_peak_hours_multiply_the_fare(): void
    {
        // Monday 08:15: (15.00 + 2 km x 5.00) x 1.20 = 30.00
        $q = $this->quote(3000, Carbon::parse('2026-01-26 08:15:00', 'Asia/Manila'));
        $this->assertSame(1.2, $q->peakMultiplier);
        $this->assertSame(5.0, $q->peakSurcharge);
        $this->assertSame(30.0, $q->total);

        // The window ends at 09:00 sharp, and Tuesday has no peak.
        $this->assertSame(1.0, $this->quote(3000, Carbon::parse('2026-01-26 09:00:00', 'Asia/Manila'))->peakMultiplier);
        $this->assertSame(1.0, $this->quote(3000, Carbon::parse('2026-01-27 08:15:00', 'Asia/Manila'))->peakMultiplier);

        // Inactive windows are ignored.
        PeakHourSchedule::where('day_of_week', 1)->update(['is_active' => false]);
        $this->assertSame(25.0, $this->quote(3000, Carbon::parse('2026-01-26 08:15:00', 'Asia/Manila'))->total);
    }

    public function test_night_differential_from_22_00_to_05_00(): void
    {
        $this->assertSame(20.0, $this->quote(800, Carbon::parse('2026-01-27 22:00:00', 'Asia/Manila'))->total);   // 15 + 5
        $this->assertSame(20.0, $this->quote(800, Carbon::parse('2026-01-27 04:59:59', 'Asia/Manila'))->total);
        $this->assertSame(15.0, $this->quote(800, Carbon::parse('2026-01-27 05:00:00', 'Asia/Manila'))->total);
        $this->assertSame(15.0, $this->quote(800, Carbon::parse('2026-01-27 21:59:59', 'Asia/Manila'))->total);

        // Time is read in Manila even when given in UTC: 14:30 UTC is 22:30 Manila.
        $this->assertSame(5.0, $this->quote(800, Carbon::parse('2026-01-27 14:30:00', 'UTC'))->nightDifferential);
    }

    public function test_overnight_peak_and_night_fee_stack(): void
    {
        // Friday 23:00 and early Saturday 01:00 are both inside Friday's 22:30-01:30 window:
        // 15.00 x 1.50 = 22.50, + 5.00 night = 27.50
        $this->assertSame(27.5, $this->quote(800, Carbon::parse('2026-01-30 23:00:00', 'Asia/Manila'))->total);
        $this->assertSame(27.5, $this->quote(800, Carbon::parse('2026-01-31 01:00:00', 'Asia/Manila'))->total);
        $this->assertSame(1.0, $this->quote(800, Carbon::parse('2026-01-31 01:30:00', 'Asia/Manila'))->peakMultiplier);
    }

    public function test_verified_discount_id_takes_exactly_20_percent_off_the_gross(): void
    {
        $senior = $this->passenger('SENIOR', verified: true);

        // Monday 08:15, 3,000 m: gross 30.00 -> discount 6.00 -> 24.00
        $q = $this->quote(3000, Carbon::parse('2026-01-26 08:15:00', 'Asia/Manila'), passenger: $senior);
        $this->assertSame(30.0, $q->grossFare);
        $this->assertSame('SENIOR', $q->discountType);
        $this->assertSame(6.0, $q->discountAmount);
        $this->assertSame(24.0, $q->total);

        // Odd amounts stay exact to the centavo: 3,333 m -> gross 26.67 -> 5.33 off -> 21.34
        $odd = $this->quote(3333, $this->offPeak, passenger: $this->passenger('PWD', verified: true));
        $this->assertSame(26.67, $odd->grossFare);
        $this->assertSame(5.33, $odd->discountAmount);
        $this->assertSame(21.34, $odd->total);
        $this->assertSame($odd->grossFare, round($odd->total + $odd->discountAmount, 2));
    }

    public function test_unverified_or_missing_discount_ids_pay_full_fare(): void
    {
        $this->assertSame('NONE', $this->quote(3000, $this->offPeak, passenger: $this->passenger('STUDENT', verified: false))->discountType);
        $this->assertSame(25.0, $this->quote(3000, $this->offPeak, passenger: $this->passenger('NONE', verified: true))->total);
    }

    public function test_weride_fares_use_each_passengers_own_distance_only(): void
    {
        // Two passengers share one tricycle from the same pickup. A goes 1.5 km north,
        // B goes 3 km east. The driver's combined route is about 5.0 km, but each pays
        // only for their own pickup-to-dropoff distance.
        $a = $this->passenger();
        $b = $this->passenger('STUDENT', verified: true);
        $bookingA = $this->booking($a, $this->at(0), $this->at(1500));
        $bookingB = $this->booking($b, $this->at(0), $this->at(0, 3000));

        $qa = $this->fares->priceBooking($bookingA, $this->toda->id, $this->offPeak);
        $qb = $this->fares->priceBooking($bookingB, $this->toda->id, $this->offPeak);

        $this->assertSame(13.5, $qa->total);     // 12.00 + 0.5 km x 3.00
        $this->assertSame(18.0, $qb->grossFare); // 12.00 + 2 km x 3.00
        $this->assertSame(14.4, $qb->total);     // student 20% off

        $bookingB->refresh();
        $this->assertEquals(14.40, $bookingB->calculated_fare);
        $this->assertSame('STUDENT', $bookingB->discount_type);
        $this->assertEquals(3.60, $bookingB->discount_amount_applied);
        $this->assertEquals(13.50, $bookingA->fresh()->calculated_fare);
        $this->assertSame('NONE', $bookingA->fresh()->discount_type);
    }

    public function test_missing_or_inactive_fare_rule_is_reported(): void
    {
        FareRule::where('trip_type', 'WERIDE')->update(['is_active' => false]);

        $this->expectException(FareUnavailableException::class);
        $this->expectExceptionMessage('This TODA has no active WERIDE fare yet.');
        $this->quote(1000, $this->offPeak, 'WERIDE');
    }

    private function booking(User $passenger, Point $pickup, Point $dropoff): Booking
    {
        return Booking::create([
            'passenger_id' => $passenger->id, 'trip_type' => 'WERIDE', 'pickup_location' => $pickup, 'dropoff_location' => $dropoff,
            'boarding_pin' => '1234', 'share_token' => Str::random(40), 'status' => 'PENDING',
        ]);
    }
}
