<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\FareRule;
use App\Models\PassengerProfile;
use App\Models\PeakHourSchedule;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\FareCalculatorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase 5 acceptance checks for the fare engine:
 * - Passenger A's WERIDE fare is the same whether or not Passenger B joins with a 5 km detour.
 * - The 20% statutory discount is deducted for verified Senior, PWD and Student profiles.
 * - Peak-hour fares scale by exactly the configured multiplier.
 */
class FareCalculatorServiceTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 14.0697;

    private const LNG = 121.3253;

    private Toda $toda;

    private FareCalculatorService $fares;

    /** Tuesday 27 Jan 2026 14:00 Manila: no peak, no night fee. */
    private Carbon $offPeak;

    protected function setUp(): void
    {
        parent::setUp();
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $this->toda = Toda::create([
            'name' => 'Acceptance TODA', 'code' => 'ACC-01', 'lgu_municipality' => 'Test',
            'boundary_polygon' => new Polygon([new LineString([$p(13.9, 121.2), $p(13.9, 121.5), $p(14.2, 121.5), $p(13.9, 121.2)], 4326)], 4326),
        ]);
        FareRule::create(['toda_id' => $this->toda->id, 'trip_type' => 'WERIDE', 'base_fare' => 12, 'base_distance_meters' => 1000, 'per_km_rate' => 3, 'night_differential_fee' => 3, 'is_active' => true]);
        FareRule::create(['toda_id' => $this->toda->id, 'trip_type' => 'IRIDE', 'base_fare' => 15, 'base_distance_meters' => 1000, 'per_km_rate' => 5, 'night_differential_fee' => 5, 'is_active' => true]);
        $this->fares = app(FareCalculatorService::class);
        $this->offPeak = Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila');
    }

    private function at(float $north, float $east = 0): Point
    {
        return new Point(self::LAT + $north / 111_195, self::LNG + $east / (111_195 * cos(deg2rad(self::LAT))), 4326);
    }

    private function passenger(string $discount = 'NONE', bool $verified = false): User
    {
        static $n = 0;
        $u = User::create(['full_name' => 'P'.++$n, 'phone_number' => '+6390300000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $u->id, 'discount_type' => $discount, 'discount_id_verified' => $verified]);

        return $u;
    }

    private function booking(User $p, Point $from, Point $to, ?Trip $trip = null): Booking
    {
        return Booking::create(['trip_id' => $trip?->id, 'passenger_id' => $p->id, 'trip_type' => 'WERIDE', 'pickup_location' => $from, 'dropoff_location' => $to,
            'boarding_pin' => '1234', 'share_token' => Str::random(40), 'status' => 'PENDING']);
    }

    public function test_passenger_a_pays_the_same_whether_or_not_b_joins_with_a_5km_detour(): void
    {
        $a = $this->passenger();
        $pickup = $this->at(0);
        $aDropoff = $this->at(2000);   // 2 km north

        // A rides alone.
        $alone = $this->fares->priceBooking($this->booking($a, $pickup, $aDropoff), $this->toda->id, $this->offPeak);

        // Same ride for A, but now shared with B, whose drop-off is a 5 km detour east.
        $driver = User::create(['full_name' => 'Driver', 'phone_number' => '+639030000099', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        $terminal = Terminal::create(['toda_id' => $this->toda->id, 'name' => 'T', 'location' => $pickup, 'geofence_radius_meters' => 50]);
        $vehicle = Vehicle::create(['driver_id' => $driver->id, 'plate_number' => '123-ABC', 'mtop_number' => 'M', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C', 'engine_number' => 'E']);
        $trip = Trip::create(['toda_id' => $this->toda->id, 'terminal_id' => $terminal->id, 'driver_id' => $driver->id, 'vehicle_id' => $vehicle->id, 'trip_type' => 'WERIDE', 'status' => 'ASSIGNED']);
        $sharedA = $this->booking($a, $pickup, $aDropoff, $trip);
        $sharedB = $this->booking($this->passenger(), $pickup, $this->at(2000, 5000), $trip);

        $withB = $this->fares->priceBooking($sharedA, $this->toda->id, $this->offPeak);
        $bQuote = $this->fares->priceBooking($sharedB, $this->toda->id, $this->offPeak);

        $this->assertSame(15.0, $alone->total);                     // 12.00 + 1 km x 3.00
        $this->assertSame($alone->total, $withB->total, 'B joining must not change A\'s fare');
        $this->assertSame($alone->distanceMeters, $withB->distanceMeters);
        $this->assertEquals(15.00, $sharedA->fresh()->calculated_fare);
        $this->assertEqualsWithDelta(5385, $bQuote->distanceMeters, 3, 'B pays for B\'s own 5.4 km, not the combined route');
    }

    public static function statutoryDiscounts(): array
    {
        return ['Senior (RA 9994)' => ['SENIOR'], 'PWD (RA 10754)' => ['PWD'], 'Student (RA 11314)' => ['STUDENT']];
    }

    #[DataProvider('statutoryDiscounts')]
    public function test_verified_discount_ids_get_exactly_20_percent_off(string $type): void
    {
        $from = $this->at(0);
        $to = $this->at(4000);   // 12.00 + 3 km x 3.00 = 21.00

        $full = $this->fares->calculateFare($this->toda->id, 'WERIDE', $from, $to, $this->offPeak, $this->passenger());
        $verified = $this->fares->calculateFare($this->toda->id, 'WERIDE', $from, $to, $this->offPeak, $this->passenger($type, true));
        $unverified = $this->fares->calculateFare($this->toda->id, 'WERIDE', $from, $to, $this->offPeak, $this->passenger($type, false));

        $this->assertSame(21.0, $full->total);
        $this->assertSame($type, $verified->discountType);
        $this->assertSame(4.2, $verified->discountAmount);
        $this->assertSame(16.8, $verified->total);                  // 21.00 x 0.80
        $this->assertSame(round($full->grossFare * 0.80, 2), $verified->total);
        $this->assertSame(21.0, $unverified->total, 'an unverified ID pays full fare');
    }

    public static function multipliers(): array
    {
        return ['x1.20' => [1.20], 'x1.35' => [1.35], 'x1.50' => [1.50], 'x2.00' => [2.00]];
    }

    #[DataProvider('multipliers')]
    public function test_peak_fare_scales_by_exactly_the_configured_multiplier(float $multiplier): void
    {
        PeakHourSchedule::create(['toda_id' => $this->toda->id, 'day_of_week' => 2, 'start_time' => '16:00:00', 'end_time' => '19:00:00', 'multiplier' => $multiplier, 'is_active' => true]);
        $from = $this->at(0);
        $to = $this->at(3000);   // IRIDE: 15.00 + 2 km x 5.00 = 25.00

        $normal = $this->fares->calculateFare($this->toda->id, 'IRIDE', $from, $to, Carbon::parse('2026-01-27 15:59:59', 'Asia/Manila'));
        $peak = $this->fares->calculateFare($this->toda->id, 'IRIDE', $from, $to, Carbon::parse('2026-01-27 17:00:00', 'Asia/Manila'));

        $this->assertSame(25.0, $normal->total);
        $this->assertSame($multiplier, $peak->peakMultiplier);
        $this->assertSame(round(25.0 * $multiplier, 2), $peak->total);
        $this->assertEqualsWithDelta($multiplier, $peak->total / $normal->total, 0.0001);
    }
}
