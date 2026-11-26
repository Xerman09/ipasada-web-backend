<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\DriverLocationUpdated;
use App\Models\DriverProfile;
use App\Models\Terminal;
use App\Models\Trip;
use App\Models\TripLocationTrack;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DriverLocationService;
use App\Services\TerminalQueueService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * Phase 7 acceptance: 10 location pings sent within 5 seconds (real time, no clock
 * tricks) each update Redis at once, while the database records only 1 track point.
 */
class TelemetryBurstTest extends TestCase
{
    use RefreshDatabase;

    private User $driver;

    private Trip $trip;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([DriverLocationUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $terminal = Terminal::firstOrFail();
        $this->driver = User::create(['full_name' => 'Burst Driver', 'phone_number' => '+639011000001', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $this->driver->id, 'license_number' => 'BRS1', 'verification_status' => 'APPROVED']);
        $vehicle = Vehicle::create(['driver_id' => $this->driver->id, 'plate_number' => '010-BRS', 'mtop_number' => 'M', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C', 'engine_number' => 'E']);
        $this->trip = Trip::create(['toda_id' => $terminal->toda_id, 'terminal_id' => $terminal->id, 'driver_id' => $this->driver->id,
            'vehicle_id' => $vehicle->id, 'trip_type' => 'IRIDE', 'status' => 'IN_PROGRESS', 'started_at' => now()]);
    }

    protected function tearDown(): void
    {
        Redis::del(DriverLocationService::GEO_KEY, DriverLocationService::SEEN_KEY, sprintf(TerminalQueueService::LOCATION_KEY, $this->driver->id), "trip:track:last:{$this->trip->id}");
        parent::tearDown();
    }

    public function test_ten_pings_in_five_seconds_update_redis_each_time_but_store_one_track_point(): void
    {
        $this->actingAs($this->driver, 'sanctum');
        $start = microtime(true);
        $lat = 14.0697;

        for ($i = 0; $i < 10; $i++) {
            $lat += 0.00003;   // about 3.3 m further north each time
            $this->postJson('/api/v1/driver/location', ['latitude' => $lat, 'longitude' => 121.3253, 'speed_kmh' => 20, 'heading' => 0, 'is_mock_gps' => false])
                ->assertOk()->assertJsonPath('stored', $i === 0);

            // Redis already has this exact fix before the next ping.
            $pos = Redis::geopos(DriverLocationService::GEO_KEY, $this->driver->id)[0];
            $this->assertEqualsWithDelta($lat, (float) $pos[1], 0.00001, "ping {$i}: GEO index updated");
            $live = json_decode(Redis::get(sprintf(TerminalQueueService::LOCATION_KEY, $this->driver->id)), true);
            $this->assertEqualsWithDelta($lat, $live['lat'], 1e-9, "ping {$i}: driver:location updated");

            usleep(400_000);
        }

        $elapsed = microtime(true) - $start;
        $this->assertLessThan(5.0, $elapsed, sprintf('all 10 pings were sent within 5 seconds (took %.2f s)', $elapsed));
        $this->assertSame(1, TripLocationTrack::where('trip_id', $this->trip->id)->count(), 'the database recorded exactly 1 track point');
        Event::assertDispatchedTimes(DriverLocationUpdated::class, 10);
    }
}
