<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\Toda;
use App\Models\User;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Phase 36.5: the rider app's "busy near ... now" card. */
class DemandHintTest extends TestCase
{
    use RefreshDatabase;

    private Toda $toda;

    private User $passenger;

    protected function setUp(): void
    {
        parent::setUp();
        // Friday 07:15.
        $this->travelTo(Carbon::parse('2026-12-18 07:15:00', 'Asia/Manila'));
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->toda = Toda::firstOrFail();
        $this->passenger = User::create(['full_name' => 'Ana Reyes', 'phone_number' => '+639008900001', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
    }

    private function booked(Carbon $at, float $lat, string $address): void
    {
        $this->travelTo($at);
        Booking::create(['passenger_id' => $this->passenger->id, 'toda_id' => $this->toda->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => new Point($lat, 121.3253, 4326), 'dropoff_location' => new Point($lat + 0.01, 121.3253, 4326),
            'pickup_address' => $address, 'boarding_pin' => '0000', 'share_token' => Str::random(40)]);
    }

    public function test_drivers_see_the_spot_where_rides_usually_start_at_this_hour(): void
    {
        $driver = User::create(['full_name' => 'Ramon Dizon', 'phone_number' => '+639008900002', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $driver->id, 'license_number' => 'DH1', 'verification_status' => 'APPROVED']);

        // No TODA yet: nothing to say.
        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/demand-hint')->assertOk()->assertJsonPath('hint', null);
        DriverTodaMembership::create(['driver_id' => $driver->id, 'toda_id' => $this->toda->id, 'body_number' => 'D-1', 'is_active' => true, 'approved_at' => now()]);

        // The last 6 Fridays at 7 am: 2 rides each from the market, 1 from the church.
        for ($week = 1; $week <= 6; $week++) {
            $friday = Carbon::parse('2026-12-18 07:00:00', 'Asia/Manila')->subWeeks($week);
            $this->booked($friday->copy()->addMinutes(5), 14.0701, 'Public market');
            $this->booked($friday->copy()->addMinutes(35), 14.0702, 'Public market');
            $this->booked($friday->copy()->addMinutes(20), 14.0801, 'Church');
            // Other hours and days do not count.
            $this->booked($friday->copy()->addHours(3), 14.0901, 'Plaza');
            $this->booked($friday->copy()->addDay(), 14.0901, 'Plaza');
        }
        $this->travelTo(Carbon::parse('2026-12-18 07:15:00', 'Asia/Manila'));

        $this->getJson('/api/v1/driver/demand-hint')->assertOk()
            ->assertJsonPath('hint.label', 'Public market')
            ->assertJsonPath('hint.usual_per_hour', 2)
            ->assertJsonPath('hint.hour', 7);

        // 10 am on a Friday: only one ride a week from the plaza, so not busy enough to mention.
        $this->travelTo(Carbon::parse('2026-12-18 10:15:00', 'Asia/Manila'));
        $this->getJson('/api/v1/driver/demand-hint')->assertOk()->assertJsonPath('hint', null);
    }
}
