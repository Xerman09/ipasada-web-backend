<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\BookingDispatchUpdated;
use App\Events\DispatchOfferSent;
use App\Events\TerminalQueueUpdated;
use App\Jobs\CheckDriverOfferTimeoutJob;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\PassengerProfile;
use App\Models\QueueLog;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 6 acceptance: a ride offer that is not accepted within 20 seconds rotates the
 * queue: the silent driver goes to the back, everyone moves up, and the new #1 gets
 * the offer, until a driver accepts.
 */
class DispatchTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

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

    private function driver(string $name, int $position): User
    {
        $d = User::create(['full_name' => $name, 'phone_number' => '+6390040000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'DT'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'DT-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (800 + $this->n).'-DSP', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => $position, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);

        return $d;
    }

    /** @return array<string, int> queue position by driver name, live slots only */
    private function line(): array
    {
        return TerminalQueue::with('driver:id,full_name')->whereIn('status', ['WAITING', 'OFFERED'])->orderBy('queue_position')->get()
            ->mapWithKeys(fn ($s) => [$s->driver->full_name => $s->queue_position])->all();
    }

    private function offeredTo(): ?string
    {
        return TerminalQueue::with('driver:id,full_name')->where('status', 'OFFERED')->first()?->driver->full_name;
    }

    /** What the queue worker does 20 seconds after each offer. */
    private function after20Seconds(): void
    {
        $this->travel(20)->seconds();
        foreach (DispatchLog::whereNull('outcome')->pluck('id') as $id) {
            app()->call([new CheckDriverOfferTimeoutJob($id), 'handle']);
        }
    }

    public function test_20_second_offer_timeout_rotates_the_queue_until_someone_accepts(): void
    {
        $ana = $this->driver('Ana', 1);
        $ben = $this->driver('Ben', 2);
        $cris = $this->driver('Cris', 3);
        $dodi = $this->driver('Dodi', 4);

        $passenger = User::create(['full_name' => 'Rider', 'phone_number' => '+639004000099', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $passenger->id, 'kyc_tier' => 'TIER_2_VERIFIED']);
        $t = $this->terminal->location;
        $key = (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$passenger->id.':'.hash('sha256', $key);
        $bookingId = $this->actingAs($passenger, 'sanctum')->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', [
            'trip_type' => 'IRIDE', 'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.02, 'dropoff_longitude' => $t->longitude, 'payment_method' => 'CASH',
            'booker_latitude' => $t->latitude + 0.002, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
            'has_baggage' => true, 'pickup_note' => '  Blue gate,   beside the sari-sari store ',
        ])->assertCreated()->assertJsonPath('booking.has_baggage', true)
            ->assertJsonPath('booking.pickup_note', 'Blue gate, beside the sari-sari store')->json('booking.id');

        // Ana (#1) gets the offer, which tells her about the baggage and the landmark.
        $this->assertSame('Ana', $this->offeredTo());
        Event::assertDispatched(DispatchOfferSent::class, fn (DispatchOfferSent $e) => $e->broadcastWith()['has_baggage'] === true
            && $e->broadcastWith()['pickup_note'] === 'Blue gate, beside the sari-sari store');
        $this->assertSame(['Ana' => 1, 'Ben' => 2, 'Cris' => 3, 'Dodi' => 4], $this->line());

        // 19 seconds: nothing yet.
        $this->travel(19)->seconds();
        app()->call([new CheckDriverOfferTimeoutJob(DispatchLog::value('id')), 'handle']);
        $this->assertSame('Ana', $this->offeredTo());
        $this->travelBack();
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila'));

        // 20 seconds, no answer: Ana to the back, Ben is #1 and gets the offer.
        $this->after20Seconds();
        $this->assertSame(['Ben' => 1, 'Cris' => 2, 'Dodi' => 3, 'Ana' => 4], $this->line());
        $this->assertSame('Ben', $this->offeredTo());

        // Ben is silent too: Cris is #1 and gets it.
        $this->after20Seconds();
        $this->assertSame(['Cris' => 1, 'Dodi' => 2, 'Ana' => 3, 'Ben' => 4], $this->line());
        $this->assertSame('Cris', $this->offeredTo());
        $this->assertSame(['TIMEOUT', 'TIMEOUT', null], DispatchLog::orderBy('offered_at')->orderBy('created_at')->pluck('outcome')->all());

        // Cris accepts: Cris leaves the line, the rest move up, the booking is matched.
        $this->app['auth']->forgetGuards();
        $offer = DispatchLog::whereNull('outcome')->firstOrFail();
        $this->actingAs($cris, 'sanctum')->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk()
            ->assertJsonPath('booking.pickup_note', 'Blue gate, beside the sari-sari store');

        $this->assertSame(['Dodi' => 1, 'Ana' => 2, 'Ben' => 3], $this->line());
        $this->assertSame('ACCEPTED', Booking::find($bookingId)->status);
        $this->assertSame($cris->id, Booking::find($bookingId)->trip->driver_id);
        $this->assertNull($this->offeredTo());
        $this->assertSame(['OFFER_TIMEOUT', 'OFFER_TIMEOUT'], QueueLog::where('event', 'OFFER_TIMEOUT')->pluck('event')->all());
        $this->assertNotNull($ana->id);
        $this->assertNotNull($ben->id);
        $this->assertNotNull($dodi->id);
    }
}
