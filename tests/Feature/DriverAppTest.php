<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\BookingDispatchUpdated;
use App\Events\DispatchOfferSent;
use App\Events\TerminalQueueUpdated;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\PassengerProfile;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\TerminalQueueService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Task 9.5: what the rider app needs besides the queue and offer endpoints of Phases 4 and 6. */
class DriverAppTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    private int $n = 0;

    /** @var list<string> */
    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila'));
        Event::fake([DispatchOfferSent::class, TerminalQueueUpdated::class, BookingDispatchUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
    }

    protected function tearDown(): void
    {
        foreach ($this->redisKeys as $k) {
            Redis::del($k);
        }
        parent::tearDown();
    }

    private function driver(?int $queuePosition = null): User
    {
        $d = User::create(['full_name' => 'Driver '.++$this->n, 'phone_number' => '+6390090000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'DA'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'DA-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (600 + $this->n).'-DAP', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);
        if ($queuePosition !== null) {
            TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => $queuePosition, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);
        }

        return $d;
    }

    private function book(bool $baggage = false): string
    {
        $p = User::create(['full_name' => 'Rider', 'phone_number' => '+639009000099', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $p->id, 'kyc_tier' => 'TIER_2_VERIFIED']);
        $t = $this->terminal->location;
        $key = (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$p->id.':'.hash('sha256', $key);

        return $this->actingAs($p, 'sanctum')->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', [
            'trip_type' => 'IRIDE', 'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.02, 'dropoff_longitude' => $t->longitude, 'payment_method' => 'CASH', 'has_baggage' => $baggage,
            'booker_latitude' => $t->latitude + 0.002, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
        ])->assertCreated()->json('booking.id');
    }

    public function test_terminals_lists_the_drivers_toda_nearest_first_with_join_status(): void
    {
        $driver = $this->driver();
        $this->driver(1);
        $far = Terminal::create(['toda_id' => $this->terminal->toda_id, 'name' => 'Far Terminal', 'location' => new Point($this->terminal->location->latitude + 0.05, $this->terminal->location->longitude, 4326),
            'geofence_radius_meters' => 50, 'is_active' => true]);
        $t = $this->terminal->location;

        // Approved, but the license photo was never verified: told before the selfie, not after.
        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/queue/terminals')->assertOk()
            ->assertJsonPath('0.can_join', false)->assertJsonPath('0.message', TerminalQueueService::NO_VERIFIED_LICENSE);
        DriverDocument::create(['driver_id' => $driver->id, 'document_type' => 'LTO_LICENSE', 'file_path' => 'drivers/x/license.jpg', 'is_verified' => true]);

        $res = $this->getJson("/api/v1/driver/queue/terminals?latitude={$t->latitude}&longitude={$t->longitude}")->assertOk();
        $this->assertSame([$this->terminal->name, 'Far Terminal'], array_column($res->json(), 'name'));
        $res->assertJsonPath('0.drivers_in_line', 1)->assertJsonPath('0.your_distance_meters', 0)->assertJsonPath('0.can_join', true)
            ->assertJsonPath('1.id', $far->id);

        // A locked wallet blocks joining, and the app shows why.
        DriverWallet::updateOrCreate(['driver_id' => $driver->id], ['balance' => -50, 'is_locked' => true]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($driver->fresh(), 'sanctum')->getJson('/api/v1/driver/queue/terminals')->assertOk()
            ->assertJsonPath('0.can_join', false)->assertJsonPath('0.reason', 'NOT_ELIGIBLE');
    }

    public function test_current_offer_covers_a_missed_broadcast_with_seconds_left_and_distances(): void
    {
        $driver = $this->driver(1);
        $this->book(baggage: true);
        $this->app['auth']->forgetGuards();

        $this->travel(5)->seconds();
        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/offers/current')->assertOk()
            ->assertJsonPath('offer.expires_in', 15)
            ->assertJsonPath('offer.has_baggage', true)
            ->assertJsonPath('offer.trip_type', 'IRIDE')
            ->assertJsonMissingPath('offer.boarding_pin');
        $offer = $this->getJson('/api/v1/driver/offers/current')->json('offer');
        $this->assertEqualsWithDelta(222, $offer['pickup_distance_meters'], 5, '0.002 degrees from the terminal');
        $this->assertEqualsWithDelta(2002, $offer['ride_distance_meters'], 10);

        // Declined: nothing open any more.
        $this->postJson("/api/v1/driver/offers/{$offer['offer_id']}/decline")->assertOk();
        $this->getJson('/api/v1/driver/offers/current')->assertOk()->assertJsonPath('offer', null);
    }

    public function test_an_expired_offer_is_not_shown(): void
    {
        $driver = $this->driver(1);
        $this->book();
        $this->app['auth']->forgetGuards();

        $this->travel(21)->seconds();
        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/offers/current')->assertOk()->assertJsonPath('offer', null);
    }
}
