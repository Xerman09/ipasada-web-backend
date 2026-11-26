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

class DriverLocationTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    private User $driver;

    private array $redisKeys = [DriverLocationService::GEO_KEY, DriverLocationService::SEEN_KEY];

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([DriverLocationUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $this->driver = $this->makeDriver('+639006000001');
    }

    protected function tearDown(): void
    {
        foreach ($this->redisKeys as $k) {
            Redis::del($k);
        }
        parent::tearDown();
    }

    private function makeDriver(string $phone): User
    {
        $d = User::create(['full_name' => 'GPS '.$phone, 'phone_number' => $phone, 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'G'.$phone, 'verification_status' => 'APPROVED']);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => substr($phone, -3).'-GPS', 'mtop_number' => 'M', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$phone, 'engine_number' => 'E'.$phone]);
        $this->redisKeys[] = sprintf(TerminalQueueService::LOCATION_KEY, $d->id);

        return $d;
    }

    private function trip(string $status = 'IN_PROGRESS'): Trip
    {
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id,
            'vehicle_id' => $this->driver->vehicles()->value('id'), 'trip_type' => 'IRIDE', 'status' => $status]);
        $this->redisKeys[] = "trip:track:last:{$trip->id}";

        return $trip;
    }

    /** Sends a fix $north metres north of the terminal. */
    private function ping(float $north = 0, array $extra = [], ?User $as = null)
    {
        $t = $this->terminal->location;
        $this->app['auth']->forgetGuards();

        return $this->actingAs($as ?? $this->driver, 'sanctum')->postJson('/api/v1/driver/location', [
            'latitude' => $t->latitude + $north / 111_195, 'longitude' => $t->longitude, 'speed_kmh' => 22, 'heading' => 10, 'is_mock_gps' => false, ...$extra,
        ]);
    }

    public function test_a_fix_goes_into_the_redis_geo_index_and_the_driver_location_key(): void
    {
        $this->ping(0)->assertOk()->assertJsonPath('trip_id', null)->assertJsonPath('stored', false);

        $pos = Redis::geopos(DriverLocationService::GEO_KEY, $this->driver->id)[0];
        $this->assertEqualsWithDelta($this->terminal->location->longitude, (float) $pos[0], 0.0001);
        $this->assertEqualsWithDelta($this->terminal->location->latitude, (float) $pos[1], 0.0001);

        // A second driver 300 m away: GEORADIUS finds both within 500 m of the terminal, one within 100 m.
        $other = $this->makeDriver('+639006000002');
        $this->ping(300, as: $other)->assertOk();
        $t = $this->terminal->location;
        $this->assertCount(2, Redis::georadius(DriverLocationService::GEO_KEY, $t->longitude, $t->latitude, 500, 'm'));
        $this->assertSame([$this->driver->id], Redis::georadius(DriverLocationService::GEO_KEY, $t->longitude, $t->latitude, 100, 'm'));

        $saved = json_decode(Redis::get(sprintf(TerminalQueueService::LOCATION_KEY, $this->driver->id)), true);
        $this->assertEqualsWithDelta($t->latitude, $saved['lat'], 1e-9);
    }

    public function test_mock_gps_and_impossible_speeds_are_rejected(): void
    {
        $this->ping(0, ['is_mock_gps' => true])->assertStatus(422)->assertJsonPath('reason', 'MOCK_GPS');
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'location_mock_gps_blocked']);
        $this->ping(0, ['speed_kmh' => 140])->assertStatus(422)->assertJsonPath('reason', 'IMPOSSIBLE_SPEED');
        $this->assertSame([], (array) Redis::geopos(DriverLocationService::GEO_KEY, $this->driver->id)[0] ?? []);

        // A reported 100 km/h is the limit and still accepted.
        $this->ping(0, ['speed_kmh' => 100])->assertOk();
    }

    public function test_a_jump_implying_over_100_kmh_is_rejected_even_if_the_phone_reports_a_low_speed(): void
    {
        $this->freezeTime();
        $this->ping(0)->assertOk();

        // 10 seconds later, 400 m away = 144 km/h.
        $this->travel(10)->seconds();
        $this->ping(400, ['speed_kmh' => 20])->assertStatus(422)->assertJsonPath('reason', 'IMPOSSIBLE_SPEED');
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'location_impossible_jump_blocked']);

        // 150 m in 10 seconds = 54 km/h: fine.
        $speed = $this->ping(150)->assertOk()->json('calculated_speed_kmh');
        $this->assertEqualsWithDelta(54, $speed, 1.5);
    }

    public function test_during_a_trip_the_fix_is_broadcast_and_stored_at_most_every_15_seconds(): void
    {
        $this->freezeTime();
        $trip = $this->trip();

        $this->ping(0)->assertOk()->assertJsonPath('trip_id', $trip->id)->assertJsonPath('stored', true);
        foreach ([1, 2, 3] as $i) {   // fixes 5, 10 and 15 seconds later, 25 m apart (18 km/h)
            $this->travel(5)->seconds();
            $this->ping($i * 25)->assertOk()->assertJsonPath('stored', false);
        }
        $this->assertSame(1, TripLocationTrack::where('trip_id', $trip->id)->count(), 'one row in the first 15 seconds');

        // Once the 15-second window has passed, the next fix is stored.
        Redis::del("trip:track:last:{$trip->id}");   // the window key expires after 15 s in Redis
        $this->ping(100)->assertOk()->assertJsonPath('stored', true);
        $this->assertSame(2, TripLocationTrack::where('trip_id', $trip->id)->count());

        $track = TripLocationTrack::where('trip_id', $trip->id)->first();
        $this->assertSame($this->driver->id, $track->driver_id);
        $this->assertEquals(22.00, $track->speed_kmh);
        Event::assertDispatchedTimes(DriverLocationUpdated::class, 5);
        Event::assertDispatched(DriverLocationUpdated::class, fn ($e) => $e->broadcastOn()[0]->name === "private-trip.{$trip->id}");
    }

    public function test_the_track_window_really_expires_after_15_seconds_in_redis(): void
    {
        $trip = $this->trip();
        $this->ping(0)->assertOk()->assertJsonPath('stored', true);

        $ttl = Redis::ttl("trip:track:last:{$trip->id}");
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(15, $ttl);
    }

    public function test_finished_trips_are_not_tracked(): void
    {
        $this->trip('COMPLETED');

        $this->ping(0)->assertOk()->assertJsonPath('trip_id', null);
        $this->assertSame(0, TripLocationTrack::count());
        Event::assertNotDispatched(DriverLocationUpdated::class);
    }

    public function test_silent_drivers_are_pruned_from_the_online_index(): void
    {
        $this->ping(0)->assertOk();
        $service = app(DriverLocationService::class);

        $this->assertSame(0, $service->pruneOffline());
        $this->travel(11)->minutes();
        $this->assertSame(1, $service->pruneOffline());
        $this->assertSame([null], Redis::geopos(DriverLocationService::GEO_KEY, $this->driver->id));
    }

    public function test_only_approved_drivers_can_send_locations(): void
    {
        $passenger = User::create(['full_name' => 'P', 'phone_number' => '+639006000099', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        $this->ping(0, as: $passenger)->assertForbidden();

        $this->driver->driverProfile->update(['verification_status' => 'SUSPENDED']);
        $this->ping(0)->assertForbidden();
    }
}
