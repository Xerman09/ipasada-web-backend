<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\DispatchOfferSent;
use App\Events\PassengerJoinedTrip;
use App\Events\TerminalQueueUpdated;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\PassengerProfile;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DispatchService;
use App\Services\TerminalQueueService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

class DispatchServiceTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    /** @var list<string> Redis keys to clean up */
    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila'));   // Tuesday afternoon: no night or peak rules
        Event::fake([DispatchOfferSent::class, PassengerJoinedTrip::class, TerminalQueueUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
    }

    protected function tearDown(): void
    {
        foreach ($this->redisKeys as $key) {
            Redis::del($key);
        }
        parent::tearDown();
    }

    /** A point $north / $east metres from the terminal. */
    private function at(float $north, float $east = 0): array
    {
        $t = $this->terminal->location;

        return [$t->latitude + $north / 111_195, $t->longitude + $east / (111_195 * cos(deg2rad($t->latitude)))];
    }

    /** An approved driver of the terminal's TODA, queued at $position. */
    private function queuedDriver(int $position, string $status = 'WAITING'): User
    {
        $d = User::create(['full_name' => 'Driver '.++$this->n, 'phone_number' => '+6390200000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'D'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'D-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (100 + $this->n).'-ABC', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => $position, 'status' => $status, 'joined_at' => now(), 'last_heartbeat_at' => now()]);
        $this->redisKeys[] = sprintf(TerminalQueueService::LOCATION_KEY, $d->id);

        return $d;
    }

    /** A Tier 1 passenger with enough completed trips to pay cash. */
    private function passenger(bool $suspended = false): User
    {
        $p = User::create(['full_name' => 'Pax '.++$this->n, 'phone_number' => '+6390200000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $p->id, 'is_suspended' => $suspended]);
        [$lat, $lng] = $this->at(0);
        foreach (range(1, 3) as $_) {
            Booking::create(['passenger_id' => $p->id, 'trip_type' => 'IRIDE', 'pickup_location' => new Point($lat, $lng, 4326), 'dropoff_location' => new Point($lat, $lng, 4326),
                'boarding_pin' => '0000', 'share_token' => Str::random(64), 'status' => 'COMPLETED']);
        }

        return $p;
    }

    private function book(User $passenger, string $type = 'IRIDE', array $pickup = [500, 0], array $dropoff = [2500, 0], array $overrides = [], ?string $key = null)
    {
        $key ??= (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$passenger->id.':'.hash('sha256', $key);
        [$plat, $plng] = $this->at(...$pickup);
        [$dlat, $dlng] = $this->at(...$dropoff);

        return $this->actingAs($passenger, 'sanctum')->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', [
            'trip_type' => $type,
            'pickup_latitude' => $plat, 'pickup_longitude' => $plng,
            'dropoff_latitude' => $dlat, 'dropoff_longitude' => $dlng,
            'payment_method' => 'CASH',
            'booker_latitude' => $plat, 'booker_longitude' => $plng, 'gps_accuracy_meters' => 8, 'is_mock_gps' => false,
            ...$overrides,
        ]);
    }

    private function accept(User $driver, string $offerId)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($driver, 'sanctum')->postJson("/api/v1/driver/offers/{$offerId}/accept");
    }

    // --- IRIDE ------------------------------------------------------------------------

    public function test_iride_is_offered_to_the_first_waiting_driver_with_a_pin_and_share_token(): void
    {
        $first = $this->queuedDriver(1);
        $this->queuedDriver(2);
        $passenger = $this->passenger();

        $res = $this->book($passenger)->assertCreated()
            ->assertJsonPath('booking.status', 'PENDING')
            ->assertJsonPath('dispatch.mode', 'OFFER_SENT')
            ->assertJsonPath('dispatch.offer_expires_in', 20)
            ->assertJsonPath('fare.total', 20)                 // 2 km: 15.00 + 1 km x 5.00
            ->assertJsonPath('booking.calculated_fare', 20);

        $this->assertMatchesRegularExpression('/^\d{4}$/', $res->json('booking.boarding_pin'));
        $this->assertSame(64, strlen($res->json('booking.share_token')));
        $booking = Booking::findOrFail($res->json('booking.id'));
        $this->assertSame('OFFERED', TerminalQueue::where('driver_id', $first->id)->value('status'));
        $this->assertDatabaseHas('dispatch_logs', ['booking_id' => $booking->id, 'driver_id' => $first->id, 'outcome' => null]);
        $this->assertDatabaseHas('payments', ['booking_id' => $booking->id, 'payment_method' => 'CASH', 'status' => 'PENDING', 'amount' => 20.00]);
        $this->assertSame(0, $booking->origin_risk_score);
        Event::assertDispatched(DispatchOfferSent::class, fn ($e) => $e->offer->driver_id === $first->id
            && $e->broadcastOn()[0]->name === "private-driver.{$first->id}"
            && ! array_key_exists('boarding_pin', $e->broadcastWith()));
    }

    public function test_the_next_booking_goes_to_the_next_waiting_driver(): void
    {
        $this->queuedDriver(1);
        $second = $this->queuedDriver(2);
        $this->book($this->passenger())->assertCreated();

        $this->book($this->passenger())->assertCreated();
        $this->assertSame('OFFERED', TerminalQueue::where('driver_id', $second->id)->value('status'));
        $this->assertSame(2, DispatchLog::count());
    }

    public function test_no_driver_nearby_refuses_and_frees_the_idempotency_key(): void
    {
        $passenger = $this->passenger();

        $this->book($passenger, key: 'retry-me')->assertStatus(409)->assertJsonPath('reason', 'NO_DRIVER_AVAILABLE');
        $this->assertSame(3, Booking::count(), 'only the 3 history bookings exist');

        $this->queuedDriver(1);
        $this->book($passenger, key: 'retry-me')->assertCreated();
    }

    public function test_drivers_too_far_away_are_not_offered(): void
    {
        $this->queuedDriver(1);
        // A TODA area big enough to hold a pickup 6 km from the terminal, so only the distance limit applies.
        [$s, $w] = $this->at(-10000, -10000);
        [$n, $e] = $this->at(10000, 10000);
        $ring = array_map(fn ($p) => new Point($p[0], $p[1], 4326), [[$s, $w], [$s, $e], [$n, $e], [$n, $w], [$s, $w]]);
        $this->terminal->toda->update(['boundary_polygon' => new Polygon([new LineString($ring, 4326)], 4326)]);

        $this->book($this->passenger(), pickup: [6000, 0], dropoff: [7000, 0])->assertStatus(409)->assertJsonPath('reason', 'NO_DRIVER_AVAILABLE');
    }

    // --- Idempotency and guards ---------------------------------------------------------

    public function test_idempotency_key_is_required_and_replays_the_same_booking(): void
    {
        $this->queuedDriver(1);
        $passenger = $this->passenger();

        $this->actingAs($passenger, 'sanctum')->postJson('/api/v1/passenger/bookings', [])->assertStatus(428)->assertJsonPath('reason', 'IDEMPOTENCY_KEY_REQUIRED');

        $first = $this->book($passenger, key: 'tap-once')->assertCreated();
        $again = $this->book($passenger, key: 'tap-once')->assertOk()->assertJsonPath('message', 'This booking was already made.');
        $this->assertSame($first->json('booking.id'), $again->json('booking.id'));
        $this->assertSame(1, Booking::where('passenger_id', $passenger->id)->where('status', 'PENDING')->count());

        $this->book($passenger, key: 'a-new-attempt')->assertStatus(409)->assertJsonPath('reason', 'ACTIVE_BOOKING_EXISTS');
    }

    public function test_origin_and_payment_checks_run_before_dispatch(): void
    {
        $driver = $this->queuedDriver(1);
        $passenger = $this->passenger();

        $this->book($passenger, overrides: ['is_mock_gps' => true], key: 'k1')->assertStatus(422)->assertJsonPath('reason', 'MOCK_GPS');
        $this->book($passenger, overrides: ['gps_accuracy_meters' => 120], key: 'k2')->assertStatus(422)->assertJsonPath('reason', 'LOW_GPS_ACCURACY');
        $this->assertSame('WAITING', TerminalQueue::where('driver_id', $driver->id)->value('status'), 'nobody was offered');

        // Booking for a pickup 400 m from where the passenger stands, paying cash: Tier 2 or GCash/Maya needed.
        [$lat, $lng] = $this->at(900);
        $this->book($passenger, overrides: ['booker_latitude' => $lat, 'booker_longitude' => $lng], key: 'k3')
            ->assertStatus(422)->assertJsonPath('reason', 'PAYMENT_UPGRADE_REQUIRED');
        $this->book($passenger, overrides: ['booker_latitude' => $lat, 'booker_longitude' => $lng, 'payment_method' => 'GCASH'], key: 'k4')
            ->assertCreated()->assertJsonPath('booking.origin_risk_score', 50);

        $this->actingAs($this->passenger(suspended: true), 'sanctum')->withHeader('Idempotency-Key', 'x')->postJson('/api/v1/passenger/bookings', [])
            ->assertForbidden();
    }

    public function test_boarding_pins_are_four_digits_including_leading_zeros(): void
    {
        $pins = array_map(fn () => DispatchService::boardingPin(), range(1, 2000));

        $this->assertSame([], array_filter($pins, fn ($p) => ! preg_match('/^\d{4}$/', $p)));
        $this->assertGreaterThan(1500, count(array_unique($pins)), 'random, not a sequence');
    }

    // --- Accepting an offer ---------------------------------------------------------------

    public function test_accepting_creates_the_trip_and_takes_the_driver_out_of_line(): void
    {
        $first = $this->queuedDriver(1);
        $second = $this->queuedDriver(2);
        $passenger = $this->passenger();
        $bookingId = $this->book($passenger)->json('booking.id');
        $offer = DispatchLog::firstOrFail();

        $res = $this->accept($first, $offer->id)->assertOk()->assertJsonPath('trip.status', 'ASSIGNED')->assertJsonPath('trip.trip_type', 'IRIDE');

        $trip = Trip::findOrFail($res->json('trip.id'));
        $this->assertSame($first->id, $trip->driver_id);
        $this->assertSame($first->vehicles()->value('id'), $trip->vehicle_id);
        $this->assertSame(['ACCEPTED', $trip->id], [Booking::find($bookingId)->status, Booking::find($bookingId)->trip_id]);
        $this->assertSame('ACCEPTED', $offer->fresh()->outcome);
        $this->assertSame('ON_TRIP', TerminalQueue::where('driver_id', $first->id)->value('status'));
        $this->assertSame(1, TerminalQueue::where('driver_id', $second->id)->value('queue_position'), 'driver #2 moves up');
        $this->assertDatabaseHas('queue_logs', ['driver_id' => $first->id, 'event' => 'TRIP_DEPARTED']);

        $this->app['auth']->forgetGuards();
        $this->actingAs($passenger, 'sanctum')->getJson("/api/v1/passenger/bookings/{$bookingId}")->assertOk()
            ->assertJsonPath('dispatch.mode', 'JOINED_TRIP')->assertJsonPath('dispatch.driver.full_name', $first->full_name);

        $this->accept($first, $offer->id)->assertStatus(409)->assertJsonPath('reason', 'OFFER_NO_LONGER_AVAILABLE');
    }

    public function test_offers_cannot_be_taken_by_others_or_after_they_expire(): void
    {
        $first = $this->queuedDriver(1);
        $other = $this->queuedDriver(2);
        $this->book($this->passenger());
        $offer = DispatchLog::firstOrFail();

        $this->accept($other, $offer->id)->assertNotFound();

        $this->travel(26)->seconds();
        $this->accept($first, $offer->id)->assertStatus(409);
        $this->assertSame('PENDING', $offer->booking->fresh()->status);
    }

    // --- WERIDE terminal pooling ----------------------------------------------------------

    public function test_weride_pools_passengers_at_the_terminal_up_to_capacity(): void
    {
        $first = $this->queuedDriver(1);
        $second = $this->queuedDriver(2);

        // Passenger A at the terminal starts the pool through the queue.
        $this->book($this->passenger(), 'WERIDE', pickup: [20, 0])->assertCreated()->assertJsonPath('dispatch.mode', 'OFFER_SENT');
        $trip = Trip::findOrFail($this->accept($first, DispatchLog::firstOrFail()->id)->json('trip.id'));
        $this->assertSame('WERIDE', $trip->trip_type);

        // B and C join the same tricycle.
        $this->book($this->passenger(), 'WERIDE', pickup: [30, 0], dropoff: [1500, 0])->assertCreated()
            ->assertJsonPath('dispatch.mode', 'JOINED_TRIP')->assertJsonPath('dispatch.trip_id', $trip->id)->assertJsonPath('booking.status', 'ACCEPTED')
            ->assertJsonPath('fare.total', 13.41);   // B's own 1.47 km: 12.00 + 0.47 km x 3.00
        $this->book($this->passenger(), 'WERIDE', pickup: [10, 0], dropoff: [800, 0])->assertCreated()->assertJsonPath('dispatch.passengers_on_trip', 3);
        Event::assertDispatchedTimes(PassengerJoinedTrip::class, 2);

        // Full at 3: D starts a new pool with the next driver.
        $this->book($this->passenger(), 'WERIDE', pickup: [15, 0])->assertCreated()->assertJsonPath('dispatch.mode', 'OFFER_SENT');
        $this->assertTrue(DispatchLog::where('driver_id', $second->id)->whereNull('outcome')->exists(), 'the new pool is offered to driver #2');
        $this->assertSame(3, Booking::where('trip_id', $trip->id)->count());
    }

    public function test_weride_requires_being_at_a_terminal(): void
    {
        $this->queuedDriver(1);

        $this->book($this->passenger(), 'WERIDE', pickup: [800, 0])->assertStatus(422)->assertJsonPath('reason', 'NOT_AT_TERMINAL');
    }

    // --- WERIDE_SHARED en-route pooling ----------------------------------------------------

    /** An IN_PROGRESS shared trip heading north whose driver is $driverNorth metres north of the terminal. */
    private function sharedTripHeadingNorth(float $driverNorth, int $passengers = 1): Trip
    {
        $driver = $this->queuedDriver(99, 'ON_TRIP');
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $driver->id,
            'vehicle_id' => $driver->vehicles()->value('id'), 'trip_type' => 'WERIDE_SHARED', 'status' => 'IN_PROGRESS', 'started_at' => now()->subMinutes(3)]);
        for ($i = 0; $i < $passengers; $i++) {
            [$plat, $plng] = $this->at(0);
            [$dlat, $dlng] = $this->at(4000);
            Booking::create(['trip_id' => $trip->id, 'passenger_id' => $this->passenger()->id, 'trip_type' => 'WERIDE_SHARED',
                'pickup_location' => new Point($plat, $plng, 4326), 'dropoff_location' => new Point($dlat, $dlng, 4326),
                'boarding_pin' => '1234', 'share_token' => Str::random(64), 'status' => 'BOARDED']);
        }
        [$lat, $lng] = $this->at($driverNorth);
        Redis::setex(sprintf(TerminalQueueService::LOCATION_KEY, $driver->id), 600, json_encode(['lat' => $lat, 'lng' => $lng, 'at' => now()->toIso8601String()]));

        return $trip;
    }

    public function test_weride_shared_joins_a_moving_trip_heading_the_same_way(): void
    {
        $trip = $this->sharedTripHeadingNorth(driverNorth: 600);
        $this->queuedDriver(1);

        // Pickup 900 m north (300 m ahead of the driver), going further north: joins.
        $this->book($this->passenger(), 'WERIDE_SHARED', pickup: [900, 0], dropoff: [3000, 50])->assertCreated()
            ->assertJsonPath('dispatch.mode', 'JOINED_TRIP')->assertJsonPath('dispatch.trip_id', $trip->id)->assertJsonPath('dispatch.passengers_on_trip', 2);
    }

    public function test_weride_shared_skips_trips_going_another_way_too_far_or_full(): void
    {
        $this->sharedTripHeadingNorth(driverNorth: 600);
        $this->queuedDriver(1);

        // Going east: no match, so it goes through the queue and starts a new shared trip.
        $this->book($this->passenger(), 'WERIDE_SHARED', pickup: [900, 0], dropoff: [900, 2500])->assertCreated()->assertJsonPath('dispatch.mode', 'OFFER_SENT');

        $this->assertSame(0, Booking::where('trip_type', 'WERIDE_SHARED')->where('status', 'ACCEPTED')->count());
    }

    public function test_weride_shared_does_not_join_a_full_trip(): void
    {
        $this->sharedTripHeadingNorth(driverNorth: 600, passengers: 3);
        $this->queuedDriver(1);

        $this->book($this->passenger(), 'WERIDE_SHARED', pickup: [900, 0], dropoff: [3000, 0])->assertCreated()->assertJsonPath('dispatch.mode', 'OFFER_SENT');
    }

    public function test_bearing_helpers(): void
    {
        $o = new Point(14.0, 121.0, 4326);
        $this->assertEqualsWithDelta(0, DispatchService::bearing($o, new Point(14.1, 121.0, 4326)), 0.1);
        $this->assertEqualsWithDelta(90, DispatchService::bearing($o, new Point(14.0, 121.1, 4326)), 0.1);
        $this->assertSame(20.0, DispatchService::headingDifference(350, 10));
    }
}
