<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\TripSafetyAlert;
use App\Jobs\DetectRouteDeviationJob;
use App\Models\Booking;
use App\Models\Terminal;
use App\Models\Trip;
use App\Models\TripLocationTrack;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\TerminalQueueService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** The route runs 2.2 km due north from the terminal; positions are given as metres north / east of the terminal. */
class RouteDeviationTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    private Trip $trip;

    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TripSafetyAlert::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();

        $driver = User::create(['full_name' => 'Route Driver', 'phone_number' => '+639008000001', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        $vehicle = Vehicle::create(['driver_id' => $driver->id, 'plate_number' => '500-RTE', 'mtop_number' => 'M', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C', 'engine_number' => 'E']);
        $passenger = User::create(['full_name' => 'Route Rider', 'phone_number' => '+639008000002', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        $this->trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $driver->id,
            'vehicle_id' => $vehicle->id, 'trip_type' => 'IRIDE', 'status' => 'IN_PROGRESS', 'started_at' => now()->subMinutes(10)]);
        Booking::create(['trip_id' => $this->trip->id, 'passenger_id' => $passenger->id, 'trip_type' => 'IRIDE',
            'pickup_location' => $this->at(0), 'dropoff_location' => $this->at(2200), 'boarding_pin' => '1234', 'share_token' => Str::random(64), 'status' => 'BOARDED']);

        $this->redisKeys = [sprintf(TerminalQueueService::LOCATION_KEY, $driver->id),
            "trip:alert:ROUTE_DEVIATION:{$this->trip->id}", "trip:alert:STATIONARY:{$this->trip->id}"];
    }

    protected function tearDown(): void
    {
        foreach ($this->redisKeys as $k) {
            Redis::del($k);
        }
        parent::tearDown();
    }

    private function at(float $north, float $east = 0): Point
    {
        $t = $this->terminal->location;

        return new Point($t->latitude + $north / 111_195, $t->longitude + $east / (111_195 * cos(deg2rad($t->latitude))), 4326);
    }

    /** The driver's live fix. */
    private function driverAt(float $north, float $east = 0, int $secondsAgo = 5): void
    {
        $p = $this->at($north, $east);
        Redis::setex($this->redisKeys[0], 600, json_encode(['lat' => $p->latitude, 'lng' => $p->longitude, 'at' => now()->subSeconds($secondsAgo)->toIso8601String()]));
    }

    /** Track points every 15 s for the last $minutes minutes at one spot. */
    private function parkedFor(float $minutes, float $north, float $east = 0): void
    {
        for ($s = (int) ($minutes * 60); $s >= 0; $s -= 15) {
            TripLocationTrack::create(['trip_id' => $this->trip->id, 'driver_id' => $this->trip->driver_id, 'location' => $this->at($north, $east), 'recorded_at' => now()->subSeconds($s)]);
        }
    }

    private function runJob(): array
    {
        return app()->call([new DetectRouteDeviationJob, 'handle']);
    }

    public function test_more_than_500_m_off_the_route_alerts_the_command_center(): void
    {
        $this->driverAt(1000, 650);

        $this->assertSame(1, $this->runJob()['deviation']);
        Event::assertDispatched(TripSafetyAlert::class, fn ($e) => $e->type === 'ROUTE_DEVIATION'
            && $e->broadcastOn()[0]->name === 'private-command-center'
            && str_contains($e->message, 'm off the expected route'));
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'trip_route_deviation', 'model_id' => $this->trip->id]);
    }

    public function test_within_500_m_of_the_route_is_fine(): void
    {
        $this->driverAt(1000, 400);

        $this->assertSame(['checked' => 1, 'deviation' => 0, 'stationary' => 0], $this->runJob());
        Event::assertNotDispatched(TripSafetyAlert::class);
    }

    public function test_the_same_alert_is_not_repeated_for_10_minutes(): void
    {
        $this->driverAt(1000, 900);

        $this->assertSame(1, $this->runJob()['deviation']);
        $this->assertSame(0, $this->runJob()['deviation']);
        Event::assertDispatchedTimes(TripSafetyAlert::class, 1);
    }

    public function test_stopped_for_over_7_minutes_away_from_any_stop_alerts(): void
    {
        $this->driverAt(1100, 0);          // on the route, halfway
        $this->parkedFor(7.5, 1100, 0);

        $this->assertSame(1, $this->runJob()['stationary']);
        Event::assertDispatched(TripSafetyAlert::class, fn ($e) => $e->type === 'STATIONARY');
    }

    public function test_stops_at_a_pickup_dropoff_or_terminal_and_short_stops_are_not_alerts(): void
    {
        $this->driverAt(2200, 0);          // at the drop-off
        $this->parkedFor(9, 2200, 0);
        $this->assertSame(0, $this->runJob()['stationary']);

        TripLocationTrack::query()->delete();
        $this->driverAt(1100, 0);
        $this->parkedFor(5, 1100, 0);       // only 5 minutes
        $this->assertSame(0, $this->runJob()['stationary']);

        TripLocationTrack::query()->delete();
        $this->parkedFor(8, 1100, 0);
        TripLocationTrack::create(['trip_id' => $this->trip->id, 'driver_id' => $this->trip->driver_id, 'location' => $this->at(1200), 'recorded_at' => now()->subMinutes(3)]);
        $this->assertSame(0, $this->runJob()['stationary'], 'it moved 100 m during the window');
    }

    public function test_trips_without_a_recent_position_or_not_in_progress_are_skipped(): void
    {
        $this->driverAt(1000, 900, secondsAgo: 600);
        $this->assertSame(0, $this->runJob()['checked']);

        $this->driverAt(1000, 900);
        $this->trip->update(['status' => 'COMPLETED']);
        $this->assertSame(0, $this->runJob()['checked']);
    }

    public function test_it_is_scheduled_every_minute(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'detect-route-deviation');

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
    }
}
