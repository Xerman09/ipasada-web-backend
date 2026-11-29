<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\BookingDispatchUpdated;
use App\Events\DispatchOfferSent;
use App\Events\PassengerJoinedTrip;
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
use App\Services\DispatchService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfferTimeoutTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    /** @var list<User> queued drivers by position */
    private array $drivers = [];

    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila'));
        Event::fake([DispatchOfferSent::class, PassengerJoinedTrip::class, TerminalQueueUpdated::class, BookingDispatchUpdated::class]);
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

    private function queue(int $count): void
    {
        foreach (range(1, $count) as $position) {
            $d = User::create(['full_name' => 'Driver '.++$this->n, 'phone_number' => '+6390100000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
            DriverProfile::create(['user_id' => $d->id, 'license_number' => 'O'.$this->n, 'verification_status' => 'APPROVED']);
            DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'O-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
            Vehicle::create(['driver_id' => $d->id, 'plate_number' => (500 + $this->n).'-XYZ', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);
            TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => $position, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);
            $this->drivers[] = $d;
        }
    }

    private function book(): Booking
    {
        $p = User::create(['full_name' => 'Pax '.++$this->n, 'phone_number' => '+6390100000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $p->id, 'kyc_tier' => 'TIER_2_VERIFIED']);
        $t = $this->terminal->location;
        $key = (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$p->id.':'.hash('sha256', $key);

        $id = $this->actingAs($p, 'sanctum')->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', [
            'trip_type' => 'IRIDE', 'pickup_latitude' => $t->latitude + 0.003, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.02, 'dropoff_longitude' => $t->longitude, 'payment_method' => 'CASH',
            'booker_latitude' => $t->latitude + 0.003, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
        ])->assertCreated()->json('booking.id');
        $this->app['auth']->forgetGuards();

        return Booking::findOrFail($id);
    }

    private function slot(User $driver): TerminalQueue
    {
        return TerminalQueue::where('driver_id', $driver->id)->firstOrFail();
    }

    private function runTimeoutJob(DispatchLog $offer): void
    {
        app()->call([new CheckDriverOfferTimeoutJob($offer->id), 'handle']);
    }

    public function test_the_timeout_job_is_queued_with_a_20_second_delay(): void
    {
        Queue::fake();
        $this->queue(1);
        $this->book();

        Queue::assertPushed(CheckDriverOfferTimeoutJob::class, function (CheckDriverOfferTimeoutJob $job) {
            return $job->offerId === DispatchLog::value('id')
                && abs(Carbon::parse($job->delay)->diffInSeconds(now()->addSeconds(20), true)) < 1;
        });
    }

    public function test_unanswered_offer_times_out_demotes_the_driver_and_goes_to_the_next(): void
    {
        $this->queue(4);
        [$a, $b, $c, $d] = $this->drivers;
        $booking = $this->book();
        $offer = DispatchLog::firstOrFail();

        // Before 20 seconds the job does nothing.
        $this->travel(19)->seconds();
        $this->runTimeoutJob($offer);
        $this->assertNull($offer->fresh()->outcome);

        $this->travel(2)->seconds();
        $this->runTimeoutJob($offer);

        $this->assertSame('TIMEOUT', $offer->fresh()->outcome);
        $this->assertSame(['WAITING', 4], [$this->slot($a)->status, $this->slot($a)->queue_position], 'A goes to the back (MAX + 1)');
        $this->assertSame([1, 2, 3], [$this->slot($b)->queue_position, $this->slot($c)->queue_position, $this->slot($d)->queue_position]);
        $this->assertSame('OFFERED', $this->slot($b)->status, 'the next driver (#1 now) gets the offer');
        $this->assertDatabaseHas('dispatch_logs', ['booking_id' => $booking->id, 'driver_id' => $b->id, 'outcome' => null]);
        $this->assertStringContainsString('Moved to #4', QueueLog::where('event', 'OFFER_TIMEOUT')->value('notes'));
        Event::assertDispatched(DispatchOfferSent::class, fn ($e) => $e->offer->driver_id === $b->id && $e->broadcastOn()[0]->name === "private-driver.{$b->id}");
        Event::assertDispatched(BookingDispatchUpdated::class, fn ($e) => $e->state === 'REOFFERED');

        // Running it again changes nothing.
        $this->runTimeoutJob($offer);
        $this->assertSame(2, DispatchLog::count());
    }

    public function test_an_accepted_offer_is_left_alone(): void
    {
        $this->queue(2);
        $this->book();
        $offer = DispatchLog::firstOrFail();

        $this->actingAs($this->drivers[0], 'sanctum')->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk();
        $this->travel(30)->seconds();
        $this->runTimeoutJob($offer);

        $this->assertSame('ACCEPTED', $offer->fresh()->outcome);
        $this->assertSame('ON_TRIP', $this->slot($this->drivers[0])->status);
        $this->assertSame(1, DispatchLog::count());
        Event::assertDispatched(BookingDispatchUpdated::class, fn ($e) => $e->state === 'ACCEPTED');
    }

    public function test_declining_works_like_an_immediate_timeout(): void
    {
        $this->queue(3);
        [$a, $b] = $this->drivers;
        $this->book();
        $offer = DispatchLog::firstOrFail();

        $this->actingAs($b, 'sanctum')->postJson("/api/v1/driver/offers/{$offer->id}/decline")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->actingAs($a, 'sanctum')->postJson("/api/v1/driver/offers/{$offer->id}/decline")->assertOk();

        $this->assertSame('DECLINED', $offer->fresh()->outcome);
        $this->assertNotNull($offer->fresh()->responded_at);
        $this->assertSame(3, $this->slot($a)->queue_position);
        $this->assertSame('OFFERED', $this->slot($b)->status);
        $this->postJson("/api/v1/driver/offers/{$offer->id}/decline")->assertStatus(409);
    }

    public function test_a_driver_who_passed_is_not_offered_the_same_booking_again(): void
    {
        $this->queue(2);
        [$a, $b] = $this->drivers;
        $booking = $this->book();

        $this->travel(21)->seconds();
        $this->runTimeoutJob(DispatchLog::where('driver_id', $a->id)->firstOrFail());   // A -> back, B offered
        $this->travel(21)->seconds();
        $this->runTimeoutJob(DispatchLog::where('driver_id', $b->id)->firstOrFail());   // B -> back; only A waits, but A passed

        $this->assertSame('CANCELLED', $booking->fresh()->status, 'nobody left who has not passed');
        $this->assertSame('FAILED', $booking->payments()->value('status'));
        $this->assertSame(['WAITING', 'WAITING'], [$this->slot($a)->status, $this->slot($b)->status]);
        Event::assertDispatched(BookingDispatchUpdated::class, fn ($e) => $e->state === 'CANCELLED' && $e->booking->id === $booking->id);
    }

    public function test_the_booking_is_cancelled_after_five_drivers(): void
    {
        $this->queue(7);
        $booking = $this->book();

        foreach (range(1, DispatchService::MAX_OFFER_ATTEMPTS) as $_) {
            $this->travel(21)->seconds();
            app(DispatchService::class)->expireStaleOffers();
        }

        $this->assertSame(5, DispatchLog::where('booking_id', $booking->id)->count());
        $this->assertSame('CANCELLED', $booking->fresh()->status);
        $this->assertSame(0, TerminalQueue::where('status', 'OFFERED')->count());
    }

    public function test_the_sweep_catches_offers_whose_job_never_ran_and_is_scheduled(): void
    {
        $this->queue(2);
        $this->book();

        $this->travel(10)->seconds();
        $this->assertSame(0, app(DispatchService::class)->expireStaleOffers());
        $this->travel(11)->seconds();
        $this->assertSame(1, app(DispatchService::class)->expireStaleOffers());

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'expire-stale-ride-offers');
        $this->assertNotNull($event);
        $this->assertSame(10, $event->repeatSeconds);
    }

    public function test_a_busy_queue_on_timeout_cancels_the_booking_instead_of_stranding_it(): void
    {
        Sleep::fake(syncWithCarbon: true);   // the lock waits advance the frozen clock instead of sleeping
        $this->queue(2);
        [$a, $b] = $this->drivers;
        $booking = $this->book();
        $offer = DispatchLog::firstOrFail();

        // Someone else holds the terminal queue lock past the 5-second wait.
        $held = Cache::lock("lock:terminal_queue:{$this->terminal->id}", 120);
        $this->assertTrue($held->get());

        $this->travel(21)->seconds();
        $this->runTimeoutJob($offer);   // must not throw

        $this->assertSame('TIMEOUT', $offer->fresh()->outcome);
        $this->assertSame('CANCELLED', $booking->fresh()->status, 'no driver could be offered, so the booking is closed');
        $this->assertSame('FAILED', $booking->payments()->value('status'));
        $this->assertSame('OFFERED', $this->slot($a)->status, 'A could not be demoted while the queue was locked');
        $this->assertSame('WAITING', $this->slot($b)->status);
        Event::assertDispatched(BookingDispatchUpdated::class, fn ($e) => $e->state === 'CANCELLED' && $e->booking->id === $booking->id);

        // Once the queue is free, the sweep sends A to the back of the line.
        $held->release();
        app(DispatchService::class)->expireStaleOffers();
        $this->assertSame(['WAITING', 2], [$this->slot($a)->status, $this->slot($a)->queue_position]);
        $this->assertSame(1, $this->slot($b)->queue_position);
        $this->assertSame(1, QueueLog::where('event', 'OFFER_TIMEOUT')->where('driver_id', $a->id)->count());
    }

    public function test_the_sweep_leaves_a_driver_who_just_accepted_alone(): void
    {
        $this->queue(2);
        $this->book();
        $offer = DispatchLog::firstOrFail();

        // The moment between the accept transaction and the move to ON_TRIP.
        $offer->update(['outcome' => 'ACCEPTED', 'responded_at' => now()]);
        app(DispatchService::class)->expireStaleOffers();

        $this->assertSame(['OFFERED', 1], [$this->slot($this->drivers[0])->status, $this->slot($this->drivers[0])->queue_position]);
    }

    public function test_drivers_behind_keep_their_order_when_someone_is_demoted(): void
    {
        $this->queue(3);
        [$a, $b, $c] = $this->drivers;
        $this->book();   // A offered
        $this->book();   // B offered (next waiting)

        $this->travel(21)->seconds();
        app(DispatchService::class)->expireStaleOffers();   // both time out

        $positions = TerminalQueue::orderBy('queue_position')->pluck('queue_position', 'driver_id');
        $this->assertSame([1, 2, 3], array_values($positions->all()), 'no gaps or duplicates');
        $this->assertSame(1, $positions[$c->id], 'C, who never had an offer, is now first');
    }
}
