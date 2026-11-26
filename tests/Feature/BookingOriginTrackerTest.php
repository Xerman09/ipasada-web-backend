<?php

namespace Tests\Feature;

use App\Contracts\ReverseGeocoder;
use App\Enums\UserRole;
use App\Exceptions\BookingOriginException;
use App\Models\Booking;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\User;
use App\Services\BookingOriginTrackerService;
use App\Services\Geocoding\NominatimGeocoder;
use App\Services\Geocoding\TodaBoundaryGeocoder;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

class BookingOriginTrackerTest extends TestCase
{
    use RefreshDatabase;

    private Toda $toda;

    private Point $pickup;

    private BookingOriginTrackerService $tracker;

    /** Tuesday 27 Jan 2026, 14:00 Manila: daytime. */
    private Carbon $day;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->toda = Toda::firstOrFail();
        $this->pickup = Terminal::where('toda_id', $this->toda->id)->firstOrFail()->location;
        $this->tracker = app(BookingOriginTrackerService::class);
        $this->day = Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila');
    }

    private function passenger(int $completedTrips = 5): User
    {
        static $n = 0;
        $user = User::create(['full_name' => 'Pax '.++$n, 'phone_number' => '+6390500000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        for ($i = 0; $i < $completedTrips; $i++) {
            Booking::create([
                'passenger_id' => $user->id, 'trip_type' => 'IRIDE', 'pickup_location' => $this->pickup, 'dropoff_location' => $this->pickup,
                'boarding_pin' => '0000', 'share_token' => Str::random(40), 'status' => 'COMPLETED',
            ]);
        }

        return $user;
    }

    /** The booker standing $meters north of the pickup. */
    private function booker(float $meters): Point
    {
        return new Point($this->pickup->latitude + $meters / 111_195, $this->pickup->longitude, 4326);
    }

    private function assess(User $p, float $offset, ?Carbon $at = null, float $accuracy = 10, bool $mock = false)
    {
        return $this->tracker->assess($p, $this->pickup, $this->booker($offset), $accuracy, $mock, $at ?? $this->day);
    }

    public function test_low_risk_booking_scores_zero(): void
    {
        $a = $this->assess($this->passenger(), 40);

        $this->assertEqualsWithDelta(40, $a->pickupOffsetMeters, 0.5);
        $this->assertSame(0, $a->riskScore);
        $this->assertSame([], $a->riskFactors);
        $this->assertSame($this->toda->lgu_municipality, $a->municipality, 'offline lookup from the TODA boundary');
    }

    public function test_offset_tiers(): void
    {
        $p = $this->passenger();

        $this->assertSame(0, $this->assess($p, 99)->riskScore, 'up to 100 m is fine');
        $this->assertSame(20, $this->assess($p, 101)->riskScore);
        $this->assertSame(20, $this->assess($p, 299)->riskScore);
        $this->assertSame(50, $this->assess($p, 301)->riskScore);
        $far = $this->assess($p, 450);
        $this->assertSame(50, $far->riskScore, 'over 300 m scores 50 (the tiers do not add up)');
        $this->assertSame('PICKUP_FAR_FROM_BOOKER', $far->riskFactors[0]['factor']);
    }

    public function test_night_window_from_21_00_to_05_00(): void
    {
        $p = $this->passenger();

        $this->assertSame(20, $this->assess($p, 10, Carbon::parse('2026-01-27 21:00:00', 'Asia/Manila'))->riskScore);
        $this->assertSame(20, $this->assess($p, 10, Carbon::parse('2026-01-28 04:59:00', 'Asia/Manila'))->riskScore);
        $this->assertSame(0, $this->assess($p, 10, Carbon::parse('2026-01-28 05:00:00', 'Asia/Manila'))->riskScore);
        $this->assertSame(0, $this->assess($p, 10, Carbon::parse('2026-01-27 20:59:59', 'Asia/Manila'))->riskScore);
        $this->assertTrue($this->assess($p, 10, Carbon::parse('2026-01-27 13:30:00', 'UTC'))->isNightBooking, '13:30 UTC is 21:30 Manila');
    }

    public function test_new_accounts_with_fewer_than_three_completed_trips(): void
    {
        $this->assertSame(20, $this->assess($this->passenger(2), 10)->riskScore);
        $this->assertSame(0, $this->assess($this->passenger(3), 10)->riskScore);

        // Cancelled trips do not count as completed.
        $p = $this->passenger(2);
        Booking::create(['passenger_id' => $p->id, 'trip_type' => 'IRIDE', 'pickup_location' => $this->pickup, 'dropoff_location' => $this->pickup,
            'boarding_pin' => '0000', 'share_token' => Str::random(40), 'status' => 'CANCELLED']);
        $this->assertSame(2, $this->assess($p, 10)->completedTrips);
    }

    public function test_factors_add_up_and_cap_at_100(): void
    {
        // Far pickup (50) + night (20) + new account (20) = 90
        $a = $this->assess($this->passenger(0), 500, Carbon::parse('2026-01-27 23:00:00', 'Asia/Manila'));

        $this->assertSame(90, $a->riskScore);
        $this->assertEqualsCanonicalizing(['PICKUP_FAR_FROM_BOOKER', 'NIGHT_BOOKING', 'NEW_ACCOUNT'], array_column($a->riskFactors, 'factor'));
    }

    public function test_mock_gps_and_poor_accuracy_are_rejected(): void
    {
        $p = $this->passenger();

        try {
            $this->assess($p, 10, mock: true);
            $this->fail('mock GPS should be rejected');
        } catch (BookingOriginException $e) {
            $this->assertSame('MOCK_GPS', $e->reason);
            $this->assertSame(422, $e->render()->getStatusCode());
        }

        $this->assertSame(0, $this->assess($p, 10, accuracy: 50)->riskScore, '50 m accuracy is accepted');
        $this->expectExceptionObject(new BookingOriginException('LOW_GPS_ACCURACY', 'Your location is only accurate to 51 m. Move to an open area or turn on precise location, then try again (needs 50 m or better).'));
        $this->assess($p, 10, accuracy: 51);
    }

    public function test_assessment_is_stored_on_the_booking(): void
    {
        $p = $this->passenger(0);
        $booking = Booking::create(['passenger_id' => $p->id, 'trip_type' => 'IRIDE', 'pickup_location' => $this->pickup, 'dropoff_location' => $this->pickup,
            'boarding_pin' => '1111', 'share_token' => Str::random(40), 'status' => 'PENDING']);

        $this->tracker->applyToBooking($booking, $this->assess($p, 150));

        $booking->refresh();
        $this->assertEqualsWithDelta(150, (float) $booking->pickup_distance_offset_meters, 0.5);
        $this->assertSame(40, $booking->origin_risk_score);   // 20 offset + 20 new account
        $this->assertSame($this->toda->lgu_municipality, $booking->origin_municipality);
    }

    public function test_outside_every_toda_the_area_is_unknown(): void
    {
        $this->assertSame(['barangay' => null, 'municipality' => null, 'province' => null], app(TodaBoundaryGeocoder::class)->lookup(new Point(10.0, 124.0, 4326)));
    }

    public function test_nominatim_fills_barangay_and_province_and_falls_back_on_failure(): void
    {
        Http::fake(['nominatim.test/*' => Http::sequence()
            ->push(['address' => ['quarter' => 'Barangay Poblacion', 'town' => 'Sample Town', 'province' => 'Laguna']])
            ->push([], 500)]);
        $geo = new NominatimGeocoder('https://nominatim.test', app(TodaBoundaryGeocoder::class));

        $this->assertSame(['barangay' => 'Barangay Poblacion', 'municipality' => 'Sample Town', 'province' => 'Laguna'], $geo->lookup($this->pickup));
        $this->assertSame(['barangay' => 'Barangay Poblacion', 'municipality' => 'Sample Town', 'province' => 'Laguna'], $geo->lookup($this->pickup), 'cached');
        Http::assertSentCount(1);

        // Another cell, vendor down: the TODA boundary still gives the municipality.
        $nearby = new Point($this->pickup->latitude + 0.002, $this->pickup->longitude, 4326);
        $this->assertSame(['barangay' => null, 'municipality' => $this->toda->lgu_municipality, 'province' => null], $geo->lookup($nearby));

        $this->assertInstanceOf(TodaBoundaryGeocoder::class, app(ReverseGeocoder::class), 'offline lookup is the default');
    }
}
