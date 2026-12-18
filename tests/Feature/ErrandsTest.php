<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\BookingDispatchUpdated;
use App\Events\DispatchOfferSent;
use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Models\Booking;
use App\Models\CommissionRecord;
use App\Models\DispatchLog;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\Errand;
use App\Models\PassengerProfile;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\SmsService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Phase 24: pabili and padala ride the same queue, dispatch and wallet as a solo ride. */
class ErrandsTest extends TestCase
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
        Storage::fake('private_vault');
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

    private function driver(): User
    {
        $d = User::create(['full_name' => 'Driver '.++$this->n, 'phone_number' => '+6390060000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'ER'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'ER-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (400 + $this->n).'-ERD', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n, 'is_active' => true]);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => 1, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);

        return $d;
    }

    private function passenger(): User
    {
        $p = User::create(['full_name' => 'Nena Cruz', 'phone_number' => '+6390060000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $p->id, 'kyc_tier' => 'TIER_2_VERIFIED']);

        return $p;
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    /** The passenger is at the drop-off (home) for pabili, at the pickup for padala. */
    private function book(User $passenger, array $errand, array $extra = []): TestResponse
    {
        $t = $this->terminal->location;
        $key = (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$passenger->id.':'.hash('sha256', $key);
        $atHome = $errand['kind'] === 'PABILI';

        return $this->as($passenger)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', $extra + [
            'trip_type' => 'WERIDE', 'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.03, 'dropoff_longitude' => $t->longitude, 'payment_method' => 'CASH',
            'booker_latitude' => $t->latitude + ($atHome ? 0.03 : 0.002), 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
            'errand' => $errand,
        ]);
    }

    private function accept(Booking $booking): User
    {
        $offer = DispatchLog::where('booking_id', $booking->id)->whereNull('outcome')->firstOrFail();
        $driver = User::findOrFail($offer->driver_id);
        $this->as($driver)->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk()->assertJsonPath('booking.errand.kind', $booking->errand->kind);

        return $driver;
    }

    public function test_pabili_is_a_solo_trip_with_a_fee_receipt_photo_and_item_cost_collected_at_delivery(): void
    {
        $this->driver();
        $nena = $this->passenger();
        $res = $this->book($nena, ['kind' => 'PABILI', 'items' => 'Paracetamol 500mg x10, 1 bottle of water', 'budget' => 200])->assertCreated()
            ->assertJsonPath('booking.trip_type', 'IRIDE')
            ->assertJsonPath('booking.errand.kind', 'PABILI')
            ->assertJsonPath('booking.errand.errand_fee', 25)
            ->assertJsonPath('booking.errand.budget', 200);
        $booking = Booking::with('errand')->findOrFail($res->json('booking.id'));
        $ride = (float) $res->json('fare.total');
        $this->assertEqualsWithDelta($ride + 25, (float) $booking->calculated_fare, 0.001);
        $this->assertEqualsWithDelta($ride + 25, (float) $booking->payments()->value('amount'), 0.001);

        $driver = $this->accept($booking);
        $booking->refresh();
        $this->postJson("/api/v1/driver/trips/{$booking->trip_id}/arrive")->assertOk();

        // No PIN for errands; the photo is the proof.
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => $booking->boarding_pin])->assertStatus(422);
        $photo = fn () => UploadedFile::fake()->image('proof.jpg', 640, 480);
        $this->post("/api/v1/driver/bookings/{$booking->id}/errand-pickup", ['photo' => $photo()], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post("/api/v1/driver/bookings/{$booking->id}/errand-pickup", ['photo' => $photo(), 'item_cost' => 250], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post("/api/v1/driver/bookings/{$booking->id}/errand-pickup", ['photo' => $photo(), 'item_cost' => 86.5], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('booking_status', 'BOARDED')
            ->assertJsonPath('errand.item_cost', 86.5);

        // Delivery needs a photo too; then the passenger pays the fare plus the items.
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff")->assertStatus(422);
        $this->post("/api/v1/driver/bookings/{$booking->id}/dropoff", ['photo' => $photo()], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('amount_due', round($ride + 25 + 86.5, 2));
        $this->postJson("/api/v1/driver/trips/{$booking->trip_id}/complete")->assertOk();

        $errand = Errand::firstOrFail();
        $this->assertNotNull($errand->delivered_at);
        Storage::disk('private_vault')->assertExists([$errand->pickup_photo_path, $errand->delivery_photo_path]);
        // Same commission as any ride, on the fare including the errand fee.
        $this->assertSame(1, CommissionRecord::where('driver_id', $driver->id)->count());

        $this->as($nena)->getJson("/api/v1/passenger/bookings/{$booking->id}")->assertOk()
            ->assertJsonPath('booking.status', 'COMPLETED')
            ->assertJsonPath('booking.errand.amount_due', round($ride + 25 + 86.5, 2));

        // The portal ride page shows the errand and its proof for disputes.
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create())->get("/admin/rides/{$booking->id}")->assertOk()
            ->assertSee('Pabili (buy and bring)')->assertSee('Paracetamol 500mg')->assertSee('₱86.50')->assertSee('Errand picked up (photo)');
        $this->get('/admin/rides?type=PABILI&from=2026-12-01&to=2026-12-31')->assertOk()->assertSee('Pabili');
    }

    public function test_the_fare_estimate_gives_errand_fees_and_checks_pabili_from_home(): void
    {
        $t = $this->terminal->location;
        $this->as($this->passenger())->postJson('/api/v1/passenger/fare-estimate', [
            'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.03, 'dropoff_longitude' => $t->longitude,
            'booker_latitude' => $t->latitude + 0.03, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
            'errand_kind' => 'PABILI',
        ])->assertOk()
            ->assertJsonPath('errands.fees.PABILI', 25)
            ->assertJsonPath('errands.fees.PADALA', 15)
            ->assertJsonPath('errands.max_budget', 1000)
            ->assertJsonPath('payment.upgrade_required', false);
    }

    public function test_pabili_needs_cash_and_a_budget_and_padala_needs_a_receiver(): void
    {
        $this->driver();
        $nena = $this->passenger();
        $this->book($nena, ['kind' => 'PABILI', 'items' => 'Bread'])->assertStatus(422)->assertJsonPath('reason', 'ERRAND_INVALID');
        $this->book($nena, ['kind' => 'PABILI', 'items' => 'Bread', 'budget' => 5000])->assertStatus(422)->assertJsonPath('reason', 'ERRAND_INVALID');
        $this->book($nena, ['kind' => 'PABILI', 'items' => 'Bread', 'budget' => 100], ['payment_method' => 'GCASH'])->assertStatus(422);
        $this->book($nena, ['kind' => 'PADALA', 'items' => 'Small box of documents'])->assertStatus(422)->assertJsonPath('reason', 'ERRAND_INVALID');
        $this->assertSame(0, Booking::count());

        $res = $this->book($nena, ['kind' => 'PADALA', 'items' => 'Small box of documents', 'recipient_name' => 'Ana Reyes', 'recipient_phone' => '09171234567'])->assertCreated()
            ->assertJsonPath('booking.errand.errand_fee', 15)
            ->assertJsonPath('booking.errand.recipient_name', 'Ana Reyes');
        $booking = Booking::with('errand')->findOrFail($res->json('booking.id'));
        $this->accept($booking);
        $booking->refresh();
        $this->getJson('/api/v1/driver/trips/current')->assertOk()->assertJsonPath('trip.bookings.0.errand.recipient_phone', '09171234567');
        $this->post("/api/v1/driver/bookings/{$booking->id}/errand-pickup", ['photo' => UploadedFile::fake()->image('box.jpg')], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('errand.item_cost', null);
        $this->post("/api/v1/driver/bookings/{$booking->id}/dropoff", ['photo' => UploadedFile::fake()->image('handover.jpg'), 'delivery_code' => $booking->errand->fresh()->delivery_code], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('amount_due', (float) $booking->calculated_fare);
    }

    /** Phase 38.1 */
    public function test_padala_receiver_gets_a_code_by_text_that_the_driver_enters_at_drop_off(): void
    {
        $sms = new class extends SmsService
        {
            /** @var list<array{0: string, 1: string}> */
            public array $texts = [];

            public function send(string $phoneNumber, string $message): bool
            {
                $this->texts[] = [$phoneNumber, $message];

                return true;
            }
        };
        $this->app->instance(SmsService::class, $sms);
        $this->driver();
        $nena = $this->passenger();
        $res = $this->book($nena, ['kind' => 'PADALA', 'items' => 'Birthday cake', 'recipient_name' => 'Ana Reyes', 'recipient_phone' => '09171234567'])->assertCreated();
        $code = $res->json('booking.errand.delivery_code');
        $this->assertMatchesRegularExpression('/^\d{4}$/', (string) $code);
        $booking = Booking::with('errand')->findOrFail($res->json('booking.id'));
        $this->assertSame([], $sms->texts, 'No text until the parcel is picked up.');

        // The driver never sees the code: not in the offer, not on the trip.
        $offer = DispatchLog::where('booking_id', $booking->id)->whereNull('outcome')->firstOrFail();
        $driver = User::findOrFail($offer->driver_id);
        $accepted = $this->as($driver)->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk();
        $this->assertStringNotContainsString('"delivery_code"', $accepted->getContent());
        $this->assertStringNotContainsString('"delivery_code"', $this->getJson('/api/v1/driver/trips/current')->assertOk()->assertJsonPath('trip.bookings.0.errand.needs_delivery_code', true)->getContent());

        $pickup = $this->post("/api/v1/driver/bookings/{$booking->id}/errand-pickup", ['photo' => UploadedFile::fake()->image('cake.jpg')], ['Accept' => 'application/json'])->assertOk();
        $this->assertStringNotContainsString('"delivery_code"', $pickup->getContent());
        $this->assertCount(1, $sms->texts);
        [$to, $text] = $sms->texts[0];
        $this->assertSame('09171234567', $to);
        $this->assertStringContainsString("code {$code}", $text);
        $this->assertStringContainsString('Nena', $text);

        $drop = fn (array $extra) => $this->post("/api/v1/driver/bookings/{$booking->id}/dropoff", ['photo' => UploadedFile::fake()->image('handover.jpg')] + $extra, ['Accept' => 'application/json']);
        $drop([])->assertStatus(422)->assertJsonValidationErrors('delivery_code');
        $wrong = $code === '0000' ? '1111' : '0000';
        $drop(['delivery_code' => $wrong])->assertStatus(422)->assertJsonPath('reason', 'INVALID_DELIVERY_CODE');
        $this->assertNull($booking->errand->fresh()->delivery_photo_path, 'A wrong code keeps no photo.');
        $this->assertSame('BOARDED', $booking->fresh()->status);
        foreach (range(2, 5) as $_) {
            $drop(['delivery_code' => $wrong])->assertStatus(422);
        }
        $drop(['delivery_code' => $code])->assertStatus(429)->assertJsonPath('reason', 'PIN_LOCKED');

        $this->travel(16)->minutes();
        $drop(['delivery_code' => $code])->assertOk()->assertJsonPath('booking_status', 'COMPLETED');
        $this->assertNotNull($booking->errand->fresh()->delivery_photo_path);
    }

    /** Phase 38.1: a padala booked before codes existed still finishes without one. */
    public function test_an_older_padala_without_a_code_finishes_without_one(): void
    {
        $this->driver();
        $nena = $this->passenger();
        $res = $this->book($nena, ['kind' => 'PADALA', 'items' => 'Documents', 'recipient_name' => 'Ana Reyes', 'recipient_phone' => '09171234567'])->assertCreated();
        $booking = Booking::with('errand')->findOrFail($res->json('booking.id'));
        $booking->errand->update(['delivery_code' => null]);
        $this->accept($booking);
        $this->post("/api/v1/driver/bookings/{$booking->id}/errand-pickup", ['photo' => UploadedFile::fake()->image('box.jpg')], ['Accept' => 'application/json'])->assertOk();
        $this->post("/api/v1/driver/bookings/{$booking->id}/dropoff", ['photo' => UploadedFile::fake()->image('handover.jpg')], ['Accept' => 'application/json'])->assertOk();
    }
}
