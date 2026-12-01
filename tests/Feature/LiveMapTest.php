<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\SosIncident;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DriverLocationService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/** Phase 4: the live operations map feed. */
class LiveMapTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    private Terminal $otherTerminal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $other = Toda::create(['name' => 'Other TODA', 'code' => 'OTHER-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326)]);
        $this->otherTerminal = Terminal::create(['toda_id' => $other->id, 'name' => 'Other Terminal', 'location' => $p(14.15, 121.15), 'geofence_radius_meters' => 50]);
        Redis::del(DriverLocationService::GEO_KEY, DriverLocationService::SEEN_KEY);
    }

    protected function tearDown(): void
    {
        Redis::del(DriverLocationService::GEO_KEY, DriverLocationService::SEEN_KEY);
        parent::tearDown();
    }

    private function driver(string $name, Terminal $terminal, float $lat, float $lng): User
    {
        $d = User::create(['full_name' => $name, 'phone_number' => '+6391000000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'LM'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $terminal->toda_id, 'body_number' => 'B-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => 'P-'.$this->n, 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);
        // As DriverLocationService does on each GPS fix.
        Redis::geoadd(DriverLocationService::GEO_KEY, $lng, $lat, $d->id);
        Redis::zadd(DriverLocationService::SEEN_KEY, now()->timestamp, $d->id);

        return $d;
    }

    private function activeTrip(User $driver, Terminal $terminal): Trip
    {
        $trip = Trip::create(['toda_id' => $terminal->toda_id, 'terminal_id' => $terminal->id, 'driver_id' => $driver->id, 'vehicle_id' => $driver->vehicles()->value('id'),
            'trip_type' => 'IRIDE', 'status' => 'IN_PROGRESS', 'started_at' => now()]);
        $t = $terminal->location;
        Booking::create(['trip_id' => $trip->id, 'passenger_id' => User::create(['full_name' => 'Pax', 'phone_number' => '+6391000009'.$this->n, 'password' => 'x', 'role' => UserRole::PASSENGER])->id,
            'trip_type' => 'IRIDE', 'status' => 'BOARDED', 'pickup_location' => new Point($t->latitude, $t->longitude, 4326),
            'dropoff_location' => new Point($t->latitude + 0.01, $t->longitude, 4326), 'dropoff_address' => '<b>Market</b>',
            'calculated_fare' => 20, 'boarding_pin' => '1111', 'share_token' => Str::random(64)]);

        return $trip;
    }

    public function test_admins_see_drivers_by_state_trips_queues_and_sos(): void
    {
        $t = $this->terminal->location;
        $riding = $this->driver('Riding Rey', $this->terminal, $t->latitude + 0.005, $t->longitude);
        $queued = $this->driver('Queued Quino', $this->terminal, $t->latitude, $t->longitude);
        $this->driver('Free Fe', $this->otherTerminal, 14.15, 121.15);
        $trip = $this->activeTrip($riding, $this->terminal);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $queued->id, 'queue_position' => 1, 'status' => 'WAITING', 'joined_at' => now()]);
        SosIncident::create(['trip_id' => $trip->id, 'reported_by_user_id' => $riding->id, 'location' => new Point($t->latitude, $t->longitude, 4326), 'status' => 'TRIGGERED']);

        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->actingAs($admin)->get('/admin/live-map')->assertOk()->assertSee('Live map');
        $feed = $this->getJson('/admin/live-map/feed')->assertOk()
            ->assertJsonPath('counts.online', 3)->assertJsonPath('counts.on_trip', 1)->assertJsonPath('counts.in_queue', 1)
            ->assertJsonPath('counts.active_trips', 1)->assertJsonPath('counts.open_sos', 1)
            ->assertJsonPath('trips.0.stops.0.boarded', true)->json();

        $states = collect($feed['drivers'])->pluck('state', 'name')->all();
        $this->assertSame('ON_TRIP', $states['Riding Rey']);
        $this->assertSame('IN_QUEUE', $states['Queued Quino']);
        $this->assertSame('ONLINE', $states['Free Fe']);
        $this->assertSame(1, collect($feed['terminals'])->firstWhere('id', $this->terminal->id)['queue']);

        // The TODA filter narrows everything to that TODA.
        $this->getJson('/admin/live-map/feed?toda='.$this->otherTerminal->toda_id)
            ->assertJsonPath('counts.online', 1)->assertJsonPath('counts.active_trips', 0)->assertJsonPath('counts.open_sos', 0)->assertJsonCount(1, 'terminals');
    }

    public function test_presidents_see_only_their_toda_and_silent_drivers_drop_off(): void
    {
        $t = $this->terminal->location;
        $this->driver('Home Driver', $this->terminal, $t->latitude, $t->longitude);
        $this->driver('Other Driver', $this->otherTerminal, 14.15, 121.15);
        $silent = $this->driver('Silent Sol', $this->terminal, $t->latitude, $t->longitude);
        Redis::zadd(DriverLocationService::SEEN_KEY, now()->subMinutes(30)->timestamp, $silent->id);

        $president = User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $this->terminal->toda_id]);
        $feed = $this->actingAs($president)->getJson('/toda/live-map/feed?toda='.$this->otherTerminal->toda_id)->assertOk()->json();
        $this->assertSame(['Home Driver'], collect($feed['drivers'])->pluck('name')->all());
        $this->get('/admin/live-map')->assertForbidden();
    }
}
