<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\RideCheckChanged;
use App\Events\TripMessageSent;
use App\Events\TripSafetyAlert;
use App\Jobs\DetectRouteDeviationJob;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\RideCheck;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Trip;
use App\Models\User;
use App\Models\UserEmergencyContact;
use App\Models\Vehicle;
use App\Services\DataRetentionService;
use App\Services\SmsService;
use App\Services\TerminalQueueService;
use App\Services\TripSafetyService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Mockery;
use Tests\TestCase;

/** Phase 19: auto-share, ride check, trip chat and the mid-shift selfie check. */
class SaferRidesTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    private User $driver;

    private User $passenger;

    private Trip $trip;

    private Booking $booking;

    private array $texts = [];

    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Event::fake([TripSafetyAlert::class, RideCheckChanged::class, TripMessageSent::class]);
        config(['services.tracking.base_url' => 'https://itrike.ph/track']);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();

        $sms = Mockery::mock(SmsService::class);
        $sms->shouldReceive('send')->andReturnUsing(function (string $to, string $message) {
            $this->texts[] = [$to, $message];

            return true;
        });
        $this->app->instance(SmsService::class, $sms);

        $this->driver = User::create(['full_name' => 'Pedro Penduko', 'phone_number' => '+639009000001', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $this->driver->id, 'license_number' => 'SAF1', 'verification_status' => 'APPROVED']);
        $vehicle = Vehicle::create(['driver_id' => $this->driver->id, 'plate_number' => '042-SAF', 'mtop_number' => 'M', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C', 'engine_number' => 'E']);
        $this->passenger = User::create(['full_name' => 'Ana Reyes', 'first_name' => 'Ana', 'phone_number' => '+639009000002', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        UserEmergencyContact::create(['user_id' => $this->passenger->id, 'contact_name' => 'Rosa', 'relationship' => 'Mother', 'contact_phone' => '+639181119999']);
        $this->trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id,
            'vehicle_id' => $vehicle->id, 'trip_type' => 'IRIDE', 'status' => 'DRIVER_ARRIVED']);
        $this->booking = Booking::create(['trip_id' => $this->trip->id, 'passenger_id' => $this->passenger->id, 'trip_type' => 'IRIDE',
            'pickup_location' => $this->at(0), 'dropoff_location' => $this->at(2200), 'boarding_pin' => '1234', 'share_token' => Str::random(64), 'status' => 'ACCEPTED']);
        $this->redisKeys = [sprintf(TerminalQueueService::LOCATION_KEY, $this->driver->id), "trip:alert:ROUTE_DEVIATION:{$this->trip->id}", "trip:alert:STATIONARY:{$this->trip->id}"];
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

    private function board(): void
    {
        $this->actingAs($this->driver, 'sanctum')->postJson("/api/v1/driver/bookings/{$this->booking->id}/pickup", ['boarding_pin' => '1234'])->assertOk();
        $this->app['auth']->forgetGuards();
    }

    private function offRoute(): void
    {
        $p = $this->at(1000, 900);
        Redis::setex($this->redisKeys[0], 600, json_encode(['lat' => $p->latitude, 'lng' => $p->longitude, 'at' => now()->toIso8601String()]));
        app()->call([new DetectRouteDeviationJob, 'handle']);
    }

    public function test_auto_share_texts_contacts_once_when_the_ride_starts(): void
    {
        // Off by default: nothing is sent.
        $this->board();
        $this->assertSame([], $this->texts);

        // Turned on in Settings, for the next ride.
        $this->actingAs($this->passenger, 'sanctum')->patchJson('/api/v1/me/preferences', ['auto_share_trips' => true])->assertOk()->assertJsonPath('auto_share_trips', true);
        $this->app['auth']->forgetGuards();
        $this->booking = Booking::create(['trip_id' => $this->trip->id, 'passenger_id' => $this->passenger->id, 'trip_type' => 'IRIDE',
            'pickup_location' => $this->at(0), 'dropoff_location' => $this->at(2200), 'boarding_pin' => '1234', 'share_token' => Str::random(64), 'status' => 'ACCEPTED']);
        $this->board();

        $this->assertCount(1, $this->texts);
        [$to, $message] = $this->texts[0];
        $this->assertSame('+639181119999', $to);
        $this->assertStringContainsString('Ana started a tricycle ride (plate 042-SAF)', $message);
        $this->assertStringContainsString('https://itrike.ph/track/'.$this->booking->share_token, $message);
        $this->assertNotNull($this->booking->fresh()->trip_shared_at);

        // Only once per ride.
        app(TripSafetyService::class)->shareTripStarted($this->booking->fresh());
        $this->assertCount(1, $this->texts);
    }

    public function test_ride_check_is_asked_and_ok_closes_it(): void
    {
        $this->board();
        $this->offRoute();

        $check = RideCheck::sole();
        $this->assertSame(['OPEN', 'ROUTE_DEVIATION'], [$check->status, $check->reason]);
        Event::assertDispatched(RideCheckChanged::class, fn ($e) => collect($e->broadcastOn())->pluck('name')->sort()->values()->all() === ['private-App.Models.User.'.$this->passenger->id, 'private-driver.'.$this->driver->id]);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->passenger->id, 'title' => 'Is everything OK?']);

        // Both apps see it on the trip.
        $this->actingAs($this->passenger, 'sanctum')->getJson("/api/v1/passenger/bookings/{$this->booking->id}")->assertJsonPath('safety.ride_check.id', $check->id);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->driver, 'sanctum')->getJson('/api/v1/driver/trips/current')->assertJsonPath('trip.safety.ride_check.id', $check->id);

        // The driver's OK alone does not close it; the passenger's does.
        $this->postJson("/api/v1/ride-checks/{$check->id}/answer", ['answer' => 'OK'])->assertOk();
        $this->assertSame('OPEN', $check->fresh()->status);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->passenger, 'sanctum')->postJson("/api/v1/ride-checks/{$check->id}/answer", ['answer' => 'OK'])->assertOk()->assertJsonPath('message', 'Thanks. Have a safe ride.');
        $this->assertSame('OK', $check->fresh()->status);
        $this->getJson("/api/v1/passenger/bookings/{$this->booking->id}")->assertJsonPath('safety.ride_check', null);

        // Outsiders cannot answer.
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::factory()->role(UserRole::PASSENGER)->create(), 'sanctum')->postJson("/api/v1/ride-checks/{$check->id}/answer", ['answer' => 'OK'])->assertForbidden();
    }

    public function test_help_raises_an_sos_and_no_answer_reaches_the_command_center(): void
    {
        $this->board();
        $this->offRoute();
        $check = RideCheck::sole();

        $this->actingAs($this->passenger, 'sanctum')->postJson("/api/v1/ride-checks/{$check->id}/answer", ['answer' => 'HELP', 'latitude' => 14.07, 'longitude' => 121.32])->assertOk();
        $this->assertSame('HELP', $check->fresh()->status);
        $this->assertDatabaseHas('sos_incidents', ['trip_id' => $this->trip->id, 'reported_by_user_id' => $this->passenger->id, 'status' => 'TRIGGERED']);

        // A new check nobody answers: after 3 minutes it goes to the command center.
        $check->update(['status' => 'OK']);
        Redis::del($this->redisKeys[1]);
        $this->offRoute();
        $second = RideCheck::where('status', 'OPEN')->sole();
        $this->travel(4)->minutes();
        Redis::del($this->redisKeys[1]);
        app()->call([new DetectRouteDeviationJob, 'handle']);
        $this->assertSame('NO_ANSWER', $second->fresh()->status);
        Event::assertDispatched(TripSafetyAlert::class, fn ($e) => $e->type === 'RIDE_CHECK_NO_ANSWER');

        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $this->actingAs($admin)->get('/admin/sos')->assertOk()->assertSee('No answer to “Is everything OK?”', false)->assertSee('Pedro Penduko')->assertSee('Ana Reyes');
        $this->post("/admin/sos/ride-checks/{$second->id}")->assertSessionHas('status');
        $this->assertSame('CHECKED', $second->fresh()->status);
    }

    public function test_trip_chat_between_passenger_and_driver(): void
    {
        $this->actingAs($this->passenger, 'sanctum')->postJson("/api/v1/bookings/{$this->booking->id}/messages", ['body' => '  Nasa may gate na po ako. '])->assertCreated()
            ->assertJsonPath('message.body', 'Nasa may gate na po ako.')->assertJsonPath('message.from', 'PASSENGER');
        Event::assertDispatched(TripMessageSent::class);
        // Chat pushes do not fill the notifications inbox.
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $this->driver->id)->count());

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->driver, 'sanctum')->getJson('/api/v1/driver/trips/current')->assertJsonPath('trip.safety.unread_messages.'.$this->booking->id, 1);
        $this->getJson("/api/v1/bookings/{$this->booking->id}/messages")->assertOk()->assertJsonPath('can_send', true)->assertJsonPath('data.0.mine', false);
        $this->postJson("/api/v1/bookings/{$this->booking->id}/messages", ['body' => 'Papunta na po.'])->assertCreated();

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->passenger, 'sanctum')->getJson("/api/v1/passenger/bookings/{$this->booking->id}")->assertJsonPath('safety.unread_messages', 1)->assertJsonPath('safety.can_chat', true);
        $this->getJson("/api/v1/bookings/{$this->booking->id}/messages")->assertJsonCount(2, 'data')->assertJsonPath('data.0.read', true);

        // Outsiders see nothing; chat closes 30 minutes after drop-off.
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::factory()->role(UserRole::PASSENGER)->create(), 'sanctum')->getJson("/api/v1/bookings/{$this->booking->id}/messages")->assertNotFound();
        $this->booking->update(['status' => 'COMPLETED', 'dropped_off_at' => now()]);
        $this->travel(31)->minutes();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->passenger, 'sanctum')->postJson("/api/v1/bookings/{$this->booking->id}/messages", ['body' => 'Hello?'])->assertStatus(409);

        // Removed by the retention cleanup after 30 days.
        $this->travel(30)->days();
        $this->assertSame(2, app(DataRetentionService::class)->run()['RETENTION_TRIP_CHAT_DAYS']);
    }

    public function test_mid_shift_selfie_check_is_asked_and_missing_it_leaves_the_line(): void
    {
        $entry = TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id, 'queue_position' => 1, 'status' => 'WAITING',
            'joined_at' => now(), 'last_heartbeat_at' => now(), 'next_selfie_check_at' => now()->addHours(3)]);
        $queue = app(TerminalQueueService::class);

        $this->assertNull($queue->checkSelfieDue($entry));
        $this->travel(181)->minutes();
        $this->assertSame('REQUESTED', $queue->checkSelfieDue($entry->fresh()));
        $this->assertNotNull($entry->fresh()->selfie_check_due_at);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->driver->id, 'title' => 'Quick selfie check']);

        // Not during an offer: only while waiting.
        $entry->update(['status' => 'OFFERED']);
        $this->travel(11)->minutes();
        $this->assertNull($queue->checkSelfieDue($entry->fresh()));
        $entry->update(['status' => 'WAITING']);
        $this->assertSame('MISSED', $queue->checkSelfieDue($entry->fresh()));
        $this->assertSame('OFFLINE', $entry->fresh()->status);
        $this->assertDatabaseHas('queue_logs', ['driver_id' => $this->driver->id, 'event' => 'SELFIE_CHECK_MISSED']);
    }
}
