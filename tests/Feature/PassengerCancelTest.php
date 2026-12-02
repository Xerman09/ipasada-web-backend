<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\BookingDispatchUpdated;
use App\Events\DispatchOfferSent;
use App\Events\DispatchOfferWithdrawn;
use App\Events\TerminalQueueUpdated;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\PassengerProfile;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DispatchService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A passenger cancels a booking that is still looking for a driver. */
class PassengerCancelTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila'));
        Event::fake([DispatchOfferSent::class, DispatchOfferWithdrawn::class, TerminalQueueUpdated::class, BookingDispatchUpdated::class]);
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

    private function driver(string $name, int $position): User
    {
        $d = User::create(['full_name' => $name, 'phone_number' => '+6390050000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'PC'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'PC-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (700 + $this->n).'-CNL', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => $position, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);

        return $d;
    }

    private function book(User $passenger): string
    {
        $t = $this->terminal->location;
        $key = (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$passenger->id.':'.hash('sha256', $key);

        return $this->actingAs($passenger, 'sanctum')->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', [
            'trip_type' => 'IRIDE', 'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.02, 'dropoff_longitude' => $t->longitude, 'payment_method' => 'CASH',
            'booker_latitude' => $t->latitude + 0.002, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
        ])->assertCreated()->json('booking.id');
    }

    private function passenger(string $phone): User
    {
        $p = User::create(['full_name' => 'Rider', 'phone_number' => $phone, 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $p->id, 'kyc_tier' => 'TIER_2_VERIFIED']);

        return $p;
    }

    public function test_cancelling_while_looking_frees_the_driver_and_costs_nothing(): void
    {
        $ana = $this->driver('Ana', 1);
        $this->driver('Ben', 2);
        $passenger = $this->passenger('+639005000099');
        $bookingId = $this->book($passenger);
        $offer = DispatchLog::whereNull('outcome')->firstOrFail();
        $this->assertSame($ana->id, $offer->driver_id);

        // Someone else cannot cancel it.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->passenger('+639005000098'), 'sanctum')->postJson("/api/v1/passenger/bookings/{$bookingId}/cancel")->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->actingAs($passenger, 'sanctum')->postJson("/api/v1/passenger/bookings/{$bookingId}/cancel")->assertOk()
            ->assertJsonPath('booking.status', 'CANCELLED')->assertJsonPath('message', 'Booking cancelled. You were not charged.');

        $this->assertSame('CANCELLED', Booking::find($bookingId)->status);
        $this->assertSame('PASSENGER_CANCELLED', $offer->fresh()->outcome);
        // Ana keeps her place at the front of the line.
        $this->assertSame(['WAITING', 1], [TerminalQueue::where('driver_id', $ana->id)->value('status'), TerminalQueue::where('driver_id', $ana->id)->value('queue_position')]);
        Event::assertDispatched(BookingDispatchUpdated::class);
        // Ana's phone is told at once, so the offer closes instead of counting down.
        Event::assertDispatched(DispatchOfferWithdrawn::class, fn (DispatchOfferWithdrawn $e) => $e->driverId === $ana->id
            && $e->broadcastWith() === ['offer_id' => $offer->id, 'reason' => 'PASSENGER_CANCELLED']
            && $e->broadcastOn()[0]->name === 'private-driver.'.$ana->id);

        // Ana's accept tap arriving late is refused, and the passenger can book again.
        $this->app['auth']->forgetGuards();
        $this->actingAs($ana, 'sanctum')->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertStatus(409);
        $this->app['auth']->forgetGuards();
        $this->book($passenger);
    }

    public function test_once_a_driver_accepts_it_can_no_longer_be_cancelled_here(): void
    {
        $ana = $this->driver('Ana', 1);
        $passenger = $this->passenger('+639005000097');
        $bookingId = $this->book($passenger);
        $offer = DispatchLog::whereNull('outcome')->firstOrFail();

        $this->app['auth']->forgetGuards();
        $this->actingAs($ana, 'sanctum')->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk();

        $this->app['auth']->forgetGuards();
        $this->actingAs($passenger, 'sanctum')->postJson("/api/v1/passenger/bookings/{$bookingId}/cancel")
            ->assertStatus(409)->assertJsonPath('reason', 'BOOKING_ALREADY_TAKEN');
        $this->assertSame('ACCEPTED', Booking::find($bookingId)->status);
    }

    public function test_the_sweep_frees_a_driver_left_offered_after_a_cancel(): void
    {
        $ana = $this->driver('Ana', 1);
        $passenger = $this->passenger('+639005000096');
        $bookingId = $this->book($passenger);
        // As if the queue was busy when the passenger cancelled: the offer is closed, Ana still OFFERED.
        DispatchLog::whereNull('outcome')->update(['outcome' => 'PASSENGER_CANCELLED']);
        Booking::whereKey($bookingId)->update(['status' => 'CANCELLED']);

        app(DispatchService::class)->expireStaleOffers();
        $this->assertSame('WAITING', TerminalQueue::where('driver_id', $ana->id)->value('status'));
    }
}
