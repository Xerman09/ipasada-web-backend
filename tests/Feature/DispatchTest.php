<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\BookingDispatchUpdated;
use App\Events\DispatchOfferSent;
use App\Events\TerminalQueueUpdated;
use App\Jobs\CheckDriverOfferTimeoutJob;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\DispatchMiss;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\PassengerProfile;
use App\Models\QueueLog;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DispatchStatsService;
use App\Services\SettlementService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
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

    /** Books an iRide from just north of the terminal; returns the response. */
    private function bookRide(string $phone, string $pay = 'CASH')
    {
        $passenger = User::create(['full_name' => 'Rider '.$phone, 'phone_number' => $phone, 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $passenger->id, 'kyc_tier' => 'TIER_2_VERIFIED']);
        $t = $this->terminal->location;
        $key = (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$passenger->id.':'.hash('sha256', $key);
        $this->app['auth']->forgetGuards();

        return $this->actingAs($passenger, 'sanctum')->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', [
            'trip_type' => 'IRIDE', 'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.02, 'dropoff_longitude' => $t->longitude, 'payment_method' => $pay,
            'booker_latitude' => $t->latitude + 0.002, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
        ]);
    }

    /** Phase 33.3: a GCash ride is paid when the driver accepts, and the fare reaches the driver's wallet. */
    public function test_a_gcash_ride_is_paid_on_accept_and_credited_to_the_driver(): void
    {
        config(['services.payments.gateway' => 'paymongo', 'services.payments.paymongo' => ['secret_key' => 'sk_test_pm', 'webhook_secret' => 'whsk_pm']]);
        Http::fake(['api.paymongo.com/v1/checkout_sessions' => Http::sequence()
            ->push(['data' => ['id' => 'cs_ride_1', 'attributes' => ['checkout_url' => 'https://checkout.paymongo.com/cs_ride_1']]])]);
        $ana = $this->driver('Ana', 1);

        $booking = Booking::findOrFail($this->bookRide('+639004000091', 'GCASH')->assertCreated()->json('booking.id'));
        $passenger = $booking->passenger;
        Http::assertNothingSent();   // nothing is charged before a driver takes the ride

        $offer = DispatchLog::whereNull('outcome')->firstOrFail();
        $this->actingAs($ana, 'sanctum')->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk();
        Http::assertSentCount(1);    // the checkout opened on accept

        $this->app['auth']->forgetGuards();
        $res = $this->actingAs($passenger, 'sanctum')->getJson("/api/v1/passenger/bookings/{$booking->id}/payment")->assertOk()
            ->assertJsonPath('checkout_url', 'https://checkout.paymongo.com/cs_ride_1')
            ->assertJsonPath('payment.status', 'PENDING');
        Http::assertSentCount(1);    // the open checkout is reused

        $fare = (float) $booking->calculated_fare;
        $body = json_encode(['data' => ['attributes' => ['type' => 'checkout_session.payment.paid', 'data' => ['id' => 'cs_ride_1',
            'attributes' => ['payments' => [['id' => 'pay_ride_1', 'attributes' => ['amount' => (int) round($fare * 100)]]]]]]]]);
        $t = time();
        $this->call('POST', '/api/v1/payments/gateway/paymongo/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_PAYMONGO_SIGNATURE' => "t={$t},te=".hash_hmac('sha256', $t.'.'.$body, 'whsk_pm')], $body)->assertOk();
        $this->getJson("/api/v1/passenger/bookings/{$booking->id}")->assertJsonPath('payment.status', 'PAID');

        // Drop-off: the commission comes off, and the fare paid online is credited to the driver.
        $booking->refresh()->update(['status' => 'COMPLETED']);
        $booking->trip->update(['status' => 'COMPLETED', 'completed_at' => now()]);
        app(SettlementService::class)->settleTrip($booking->trip->fresh());
        $rate = SettlementService::commissionRate($this->terminal->toda->lgu_municipality);
        $this->assertEqualsWithDelta($fare - round($fare * $rate, 2), (float) DriverWallet::where('driver_id', $ana->id)->value('balance'), 0.001);
        $this->assertSame('PAID', $booking->payments()->value('status'));
    }

    /** Phase 32.3: rides with no driver, offers timed out and time to accept, by town and hour. */
    public function test_dispatch_numbers_by_town_and_hour(): void
    {
        $town = $this->terminal->toda->lgu_municipality;
        $stats = app(DispatchStatsService::class);

        // 2 PM: nobody is waiting, so the ride is refused and counted as a miss.
        $this->bookRide('+639004000081')->assertStatus(409)->assertJsonPath('reason', 'NO_DRIVER_AVAILABLE');
        $this->assertSame(1, DispatchMiss::where('reason', DispatchMiss::NONE_WAITING)->where('toda_id', $this->terminal->toda_id)->count());

        // Two drivers join. Ana lets the next ride time out; Ben accepts it 25 seconds after booking.
        $this->driver('Ana', 1);
        $ben = $this->driver('Ben', 2);
        $bookingId = $this->bookRide('+639004000082')->assertCreated()->json('booking.id');
        $this->assertSame($this->terminal->toda_id, Booking::find($bookingId)->toda_id, 'bookings remember their TODA');
        $this->after20Seconds();
        $this->travel(5)->seconds();
        $offer = DispatchLog::whereNull('outcome')->firstOrFail();
        $this->app['auth']->forgetGuards();
        $this->actingAs($ben, 'sanctum')->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk();

        $row = $stats->byTown(null)->firstWhere('key', $town);
        $this->assertSame(2, $row['requests']);
        $this->assertSame(1, $row['no_driver']);
        $this->assertSame(50.0, $row['no_driver_rate']);
        $this->assertSame(2, $row['offers']);
        $this->assertSame(1, $row['timed_out']);
        $this->assertSame(0, $row['first_offer_s']);
        $this->assertSame(25, $row['accept_s']);

        $this->assertSame([14], $stats->byHour(null)->pluck('key')->all(), 'grouped by the hour in Manila time');
        $this->assertSame(['requests' => 2, 'no_driver' => 1, 'timed_out' => 1, 'offers' => 2, 'no_driver_rate' => 50.0], $stats->totals(null));
        $this->assertTrue($stats->byTown(collect(['Another Town']))->isEmpty(), 'an admin of another town sees none of it');

        // Phase 36.6: this week against the week before.
        $compare = $stats->comparison(null);
        $this->assertSame([0, 25, 2], [$compare['current']['first_offer_s'], $compare['current']['accept_s'], $compare['current']['requests']]);
        $this->assertSame([null, 0], [$compare['previous']['accept_s'], $compare['previous']['requests']]);
        $this->travel(8)->days();
        $compare = $stats->comparison(null);
        $this->assertSame(0, $compare['current']['requests']);
        $this->assertSame([25, 50.0], [$compare['previous']['accept_s'], $compare['previous']['no_driver_rate']]);
    }

    /** Phase 32.4: an alert email when a town's rides find no driver, with limits from Configuration. */
    public function test_too_many_rides_with_no_driver_send_an_alert(): void
    {
        $town = $this->terminal->toda->lgu_municipality;
        $key = 'dispatch-no-driver-'.Str::slug($town);
        // Nobody is waiting: five refused rides in the hour.
        foreach (range(1, 5) as $i) {
            $this->bookRide('+63900400007'.$i)->assertStatus(409);
        }
        $stats = app(DispatchStatsService::class);
        $setting = fn (string $k, string $v) => SystemConfiguration::where('key', $k)->update(['value' => $v]);

        $this->assertSame([$key], array_column($stats->alerts(), 'key'));
        $setting('DISPATCH_ALERT_MIN_RIDES', '6');
        $this->assertSame([], $stats->alerts(), 'too few rides in the hour to judge');
        $setting('DISPATCH_ALERT_MIN_RIDES', '5');
        $setting('DISPATCH_ALERT_NO_DRIVER_PERCENT', '0');
        $this->assertSame([], $stats->alerts(), '0 turns the alert off');
        $setting('DISPATCH_ALERT_NO_DRIVER_PERCENT', '25');

        config(['mail.default' => 'array', 'operations.alerts.email' => 'ops@example.test', 'operations.alerts.always' => true]);
        $this->artisan('itrike:health-alerts')->assertSuccessful();
        $subjects = collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage()->getSubject());
        $this->assertContains("[iPasada] {$town}: 100% of rides found no driver", $subjects->all());

        // An hour later the window has moved on.
        $this->travel(61)->minutes();
        $this->assertSame([], $stats->alerts());
    }

    public function test_a_ride_nobody_accepts_counts_as_no_driver(): void
    {
        $this->driver('Ana', 1);
        $bookingId = $this->bookRide('+639004000083')->assertCreated()->json('booking.id');

        // Ana, the only driver, lets it run out: nobody else is left, so the booking is given up.
        $this->after20Seconds();

        $this->assertSame('CANCELLED', Booking::find($bookingId)->status);
        $this->assertSame(1, DispatchMiss::where('reason', DispatchMiss::NONE_ACCEPTED)->where('booking_id', $bookingId)->count());
        $row = app(DispatchStatsService::class)->byTown(null)->first();
        $this->assertSame(1, $row['requests']);
        $this->assertSame(1, $row['no_driver']);
        $this->assertNull($row['accept_s']);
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
