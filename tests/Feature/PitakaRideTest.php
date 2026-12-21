<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\BookingDispatchUpdated;
use App\Events\DispatchOfferSent;
use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Exceptions\PitakaException;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\PassengerProfile;
use App\Models\PassengerWalletHold;
use App\Models\Payment;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WalletTransaction;
use App\Services\PitakaService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Phase 45.5 and 45.7: rides paid with Pitaka, from booking to the driver's wallet. */
class PitakaRideTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    /** @var list<string> */
    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-03 14:00:00', 'Asia/Manila'));
        Event::fake([DispatchOfferSent::class, TerminalQueueUpdated::class, BookingDispatchUpdated::class, TripStatusChanged::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        SystemConfiguration::where('key', PitakaService::SWITCH)->update(['value' => '1']);
        $this->terminal = Terminal::firstOrFail();
    }

    protected function tearDown(): void
    {
        foreach ($this->redisKeys as $k) {
            Redis::del($k);
        }
        parent::tearDown();
    }

    private function driver(): User
    {
        $d = User::create(['full_name' => 'Driver '.++$this->n, 'phone_number' => '+6390070000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'PK'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'PK-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (500 + $this->n).'-PKT', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n, 'is_active' => true]);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => 1, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);
        DriverWallet::create(['driver_id' => $d->id, 'balance' => 100, 'is_locked' => false]);

        return $d;
    }

    private function passenger(float $pitaka = 0): User
    {
        $p = User::create(['full_name' => 'Lito Reyes', 'phone_number' => '+6390070000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $p->id, 'kyc_tier' => 'TIER_2_VERIFIED']);
        if ($pitaka > 0) {
            app(PitakaService::class)->credit($p->id, $pitaka, 'CREDIT', 'Test credit');
        }

        return $p;
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    private function book(User $passenger, string $method = 'PITAKA', array $extra = []): TestResponse
    {
        $t = $this->terminal->location;
        $key = (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$passenger->id.':'.hash('sha256', $key);

        return $this->as($passenger)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', $extra + [
            'trip_type' => 'IRIDE', 'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.03, 'dropoff_longitude' => $t->longitude, 'payment_method' => $method,
            'booker_latitude' => $t->latitude + 0.002, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
        ]);
    }

    /** The driver offered the ride accepts it and arrives at the pickup. */
    private function acceptAndArrive(Booking $booking): User
    {
        $offer = DispatchLog::where('booking_id', $booking->id)->whereNull('outcome')->firstOrFail();
        $driver = User::findOrFail($offer->driver_id);
        $this->as($driver)->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk();
        $this->postJson('/api/v1/driver/trips/'.$booking->fresh()->trip_id.'/arrive')->assertOk();

        return $driver;
    }

    private function available(User $p): float
    {
        return app(PitakaService::class)->wallet($p)->available();
    }

    public function test_a_ride_paid_with_pitaka_goes_to_the_driver_wallet(): void
    {
        $driver = $this->driver();
        $lito = $this->passenger(200);

        $res = $this->book($lito)->assertCreated();
        $booking = Booking::findOrFail($res->json('booking.id'));
        $fare = (float) $booking->calculated_fare;
        $this->assertGreaterThan(0, $fare);
        $this->assertEqualsWithDelta(200 - $fare, $this->available($lito), 0.001);   // held, not yet taken
        $this->as($lito)->getJson("/api/v1/passenger/bookings/{$booking->id}")->assertOk()
            ->assertJsonPath('payment.method', 'PITAKA')->assertJsonPath('payment.status', 'PENDING');

        $this->acceptAndArrive($booking);
        // The driver sees it is paid before the drop-off, so nothing is collected without signal either.
        $this->getJson('/api/v1/driver/trips/current')->assertOk()
            ->assertJsonPath('trip.bookings.0.paid_in_app', $fare)->assertJsonPath('trip.bookings.0.cash_due', 0);
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => $booking->boarding_pin])->assertOk();
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff")->assertOk()
            ->assertJsonPath('paid_by_pitaka', $fare)
            ->assertJsonPath('amount_due', 0);          // nothing to collect
        $this->postJson('/api/v1/driver/trips/'.$booking->fresh()->trip_id.'/complete')->assertOk();

        $wallet = app(PitakaService::class)->wallet($lito);
        $this->assertEqualsWithDelta(200 - $fare, (float) $wallet->balance, 0.001);
        $this->assertSame(0.0, (float) $wallet->held);
        $this->assertSame('PAID', Payment::where('booking_id', $booking->id)->value('status'));

        // The driver's wallet: commission out, the Pitaka fare in.
        $payout = WalletTransaction::where('type', 'TRIP_PAYOUT')->firstOrFail();
        $this->assertEqualsWithDelta($fare, (float) $payout->amount, 0.001);
        $commission = -(float) WalletTransaction::where('type', 'COMMISSION_DEDUCTION')->value('amount');
        $this->assertEqualsWithDelta(100 - $commission + $fare, (float) DriverWallet::where('driver_id', $driver->id)->value('balance'), 0.001);
    }

    public function test_a_booking_is_refused_when_pitaka_is_short_or_off(): void
    {
        $this->driver();
        $lito = $this->passenger(5);

        $this->book($lito)->assertStatus(422)->assertJsonPath('reason', PitakaException::SHORT);
        SystemConfiguration::where('key', PitakaService::SWITCH)->update(['value' => '0']);
        $this->book($this->passenger(500))->assertStatus(422)->assertJsonPath('reason', PitakaException::OFF);

        $this->assertSame(0, Booking::count());
        $this->assertSame(0, PassengerWalletHold::count());
        $this->assertSame(1, TerminalQueue::where('status', 'WAITING')->count());   // the driver was not offered anything
    }

    public function test_pabili_cannot_be_paid_with_pitaka(): void
    {
        $this->driver();
        $this->book($this->passenger(500), 'PITAKA', ['errand' => ['kind' => 'PABILI', 'items' => 'Bread', 'budget' => 100]])
            ->assertStatus(422)->assertJsonPath('reason', 'ERRAND_INVALID');
        $this->assertSame(0, PassengerWalletHold::count());
    }

    public function test_a_cancelled_booking_gives_the_fare_back(): void
    {
        $this->driver();
        $lito = $this->passenger(200);
        $booking = Booking::findOrFail($this->book($lito)->assertCreated()->json('booking.id'));
        $this->assertLessThan(200, $this->available($lito));

        $this->as($lito)->postJson("/api/v1/passenger/bookings/{$booking->id}/cancel")->assertOk();

        $this->assertSame(200.0, $this->available($lito));
        $this->assertSame('RELEASED', PassengerWalletHold::where('booking_id', $booking->id)->value('status'));
        $this->assertSame('FAILED', Payment::where('booking_id', $booking->id)->value('status'));
    }

    public function test_a_no_show_gives_the_fare_back(): void
    {
        $this->driver();
        $lito = $this->passenger(200);
        $booking = Booking::findOrFail($this->book($lito)->assertCreated()->json('booking.id'));
        $this->acceptAndArrive($booking);
        $this->travel(6)->minutes();

        $t = $this->terminal->location;
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/no-show", ['latitude' => $t->latitude + 0.002, 'longitude' => $t->longitude, 'is_mock_gps' => false])
            ->assertOk()->assertJsonPath('booking_status', 'NO_SHOW');

        $this->assertSame(200.0, (float) app(PitakaService::class)->wallet($lito)->balance);
        $this->assertSame(200.0, $this->available($lito));
    }

    public function test_the_fare_sheet_shows_what_pitaka_can_spend(): void
    {
        $this->driver();
        $lito = $this->passenger(150);
        $t = $this->terminal->location;
        $estimate = fn () => $this->as($lito)->postJson('/api/v1/passenger/fare-estimate', [
            'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude, 'dropoff_latitude' => $t->latitude + 0.03, 'dropoff_longitude' => $t->longitude,
            'booker_latitude' => $t->latitude + 0.002, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
        ]);

        $estimate()->assertOk()->assertJsonPath('pitaka.available', true)->assertJsonPath('pitaka.balance', 150);
        SystemConfiguration::where('key', PitakaService::SWITCH)->update(['value' => '0']);
        $estimate()->assertOk()->assertJsonPath('pitaka.available', false)->assertJsonMissingPath('pitaka.balance');
    }

    public function test_pitaka_can_be_the_usual_way_to_pay(): void
    {
        $this->as($this->passenger())->patchJson('/api/v1/me/preferences', ['default_payment_method' => 'PITAKA'])->assertOk();
        $this->patchJson('/api/v1/me/preferences', ['default_payment_method' => 'WALLET_CREDIT'])->assertJsonValidationErrors('default_payment_method');
    }
}
