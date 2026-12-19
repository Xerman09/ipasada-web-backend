<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Exceptions\QueueJoinException;
use App\Models\Booking;
use App\Models\CommissionRecord;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\Payment;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WalletTopup;
use App\Models\WalletTransaction;
use App\Services\SettlementService;
use App\Services\TerminalQueueService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

class SettlementTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_gcash';

    private int $n = 0;

    private Terminal $terminal;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TripStatusChanged::class, TerminalQueueUpdated::class]);
        config(['services.payments.gcash.webhook_secret' => self::SECRET, 'services.payments.maya.webhook_secret' => null]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $this->driver = $this->user(UserRole::DRIVER);
        DriverProfile::create(['user_id' => $this->driver->id, 'license_number' => 'S1', 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $this->driver->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'S-1', 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $this->driver->id, 'plate_number' => '222-SET', 'mtop_number' => 'M', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C', 'engine_number' => 'E']);
    }

    private function user(UserRole $role, ?string $todaId = null): User
    {
        return User::create(['full_name' => $role->value.' '.++$this->n, 'phone_number' => '+6390030000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role, 'toda_id' => $todaId]);
    }

    /** A completed trip with bookings at these fares (status COMPLETED unless given as [fare, status]). */
    private function completedTrip(array $fares, string $payment = 'CASH'): Trip
    {
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id,
            'vehicle_id' => $this->driver->vehicles()->value('id'), 'trip_type' => 'WERIDE', 'status' => 'COMPLETED', 'completed_at' => now()]);
        $p = $this->terminal->location;
        foreach ($fares as $fare) {
            [$amount, $status] = is_array($fare) ? $fare : [$fare, 'COMPLETED'];
            $b = Booking::create(['trip_id' => $trip->id, 'passenger_id' => $this->user(UserRole::PASSENGER)->id, 'trip_type' => 'WERIDE',
                'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326),
                'calculated_fare' => $amount, 'boarding_pin' => '1111', 'share_token' => Str::random(64), 'status' => $status]);
            Payment::create(['booking_id' => $b->id, 'passenger_id' => $b->passenger_id, 'amount' => $amount, 'payment_method' => $payment, 'status' => 'PENDING']);
        }

        return $trip;
    }

    private function wallet(float $balance = 50): DriverWallet
    {
        return DriverWallet::create(['driver_id' => $this->driver->id, 'balance' => $balance, 'is_locked' => $balance < 0]);
    }

    private function webhook(array $body, string $provider = 'gcash', ?string $secret = self::SECRET, ?int $sentAt = null)
    {
        $raw = json_encode($body);
        // A unique timestamp per call (counting back from the first call), so two calls are two
        // separate gateway requests.
        $this->webhookBase ??= time();
        $ts = (string) ($sentAt ?? $this->webhookBase - $this->webhookSeq++);
        $sig = $secret ? hash_hmac('sha256', $ts.'.'.$raw, $secret) : 'nope';

        return $this->sendSignedWebhook($provider, $raw, $ts, $sig);
    }

    private ?int $webhookBase = null;

    private int $webhookSeq = 0;

    private function sendSignedWebhook(string $provider, string $raw, string $ts, string $sig)
    {
        return $this->call('POST', "/api/v1/payments/webhook/{$provider}", [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_TIMESTAMP' => $ts, 'HTTP_X_SIGNATURE' => $sig,
        ], $raw);
    }

    // --- settleTrip --------------------------------------------------------------------------

    public function test_settle_trip_takes_10_percent_of_all_completed_fares_from_the_wallet(): void
    {
        $wallet = $this->wallet(50);
        $trip = $this->completedTrip([24.00, 18.50, [30.00, 'NO_SHOW']]);   // gross counts completed bookings only: 42.50

        $record = app(SettlementService::class)->settleTrip($trip);

        $this->assertEquals(42.50, $record->gross_fare);
        $this->assertEquals(0.100, $record->commission_rate);
        $this->assertEquals(4.25, $record->commission_amount);
        $this->assertEquals(45.75, $wallet->fresh()->balance);
        $this->assertFalse($wallet->fresh()->is_locked);
        $this->assertDatabaseHas('wallet_transactions', ['wallet_id' => $wallet->id, 'amount' => -4.25, 'type' => 'COMMISSION_DEDUCTION', 'reference_id' => $trip->id]);
        $this->assertSame(2, Payment::where('status', 'PAID')->count(), 'cash collected for the 2 completed rides');
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'trip_settled', 'model_id' => $trip->id]);

        // Settling again charges nothing more.
        app(SettlementService::class)->settleTrip($trip);
        $this->assertSame(1, CommissionRecord::count());
        $this->assertEquals(45.75, $wallet->fresh()->balance);
    }

    public function test_the_commission_rate_comes_from_system_configuration(): void
    {
        SystemConfiguration::where('key', 'DEFAULT_COMMISSION_RATE')->update(['value' => '0.08']);
        $wallet = $this->wallet(10);

        $record = app(SettlementService::class)->settleTrip($this->completedTrip([50.00]));

        $this->assertEquals(4.00, $record->commission_amount);
        $this->assertEquals(6.00, $wallet->fresh()->balance);
    }

    public function test_a_negative_balance_locks_the_wallet_and_blocks_the_queue(): void
    {
        $wallet = $this->wallet(2.00);

        app(SettlementService::class)->settleTrip($this->completedTrip([40.00]));   // 4.00 commission

        $this->assertEquals(-2.00, $wallet->fresh()->balance);
        $this->assertTrue($wallet->fresh()->is_locked);

        $problem = app(TerminalQueueService::class)->eligibilityProblem($this->driver->fresh(), $this->terminal);
        $this->assertInstanceOf(QueueJoinException::class, $problem);
        $this->assertStringContainsString('wallet is locked', $problem->getMessage());
    }

    public function test_a_wallet_is_created_when_the_driver_has_none_and_empty_trips_cost_nothing(): void
    {
        $this->assertNull(app(SettlementService::class)->settleTrip($this->completedTrip([[25.00, 'NO_SHOW']])));
        $this->assertSame(0, CommissionRecord::count());

        app(SettlementService::class)->settleTrip($this->completedTrip([20.00]));
        $this->assertEquals(-2.00, DriverWallet::where('driver_id', $this->driver->id)->value('balance'));
    }

    public function test_completing_a_trip_through_the_api_settles_it(): void
    {
        $this->wallet(1.00);
        $trip = $this->completedTrip([]);
        $trip->update(['status' => 'IN_PROGRESS', 'completed_at' => null]);
        $p = $this->terminal->location;
        Booking::create(['trip_id' => $trip->id, 'passenger_id' => $this->user(UserRole::PASSENGER)->id, 'trip_type' => 'WERIDE',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude, $p->longitude, 4326),
            'calculated_fare' => 30, 'boarding_pin' => '1111', 'share_token' => Str::random(64), 'status' => 'COMPLETED']);

        $this->actingAs($this->driver, 'sanctum')->postJson("/api/v1/driver/trips/{$trip->id}/complete")->assertOk()
            ->assertJsonPath('commission', 3)->assertJsonPath('wallet.balance', -2)->assertJsonPath('wallet.is_locked', true)
            ->assertJsonPath('message', 'Trip completed. Your wallet is below ₱0.00, so top up before joining a queue again.');
    }

    // --- topUpWallet ---------------------------------------------------------------------------

    public function test_top_up_credits_unlocks_at_zero_and_records_the_transaction(): void
    {
        $wallet = $this->wallet(-15.00);
        $service = app(SettlementService::class);

        $service->topUpWallet($this->driver->id, 10, 'TODA_CASH');
        $this->assertEquals(-5.00, $wallet->fresh()->balance);
        $this->assertTrue($wallet->fresh()->is_locked, 'still below zero');

        $service->topUpWallet($this->driver->id, 5, 'GCASH', 'GC-123');
        $this->assertEquals(0.00, $wallet->fresh()->balance);
        $this->assertFalse($wallet->fresh()->is_locked, 'exactly ₱0.00 unlocks');
        $this->assertDatabaseHas('wallet_transactions', ['wallet_id' => $wallet->id, 'type' => 'TOP_UP', 'source' => 'GCASH', 'external_reference' => 'GCASH:GC-123', 'amount' => 5.00]);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'wallet_top_up', 'model_id' => $wallet->id]);

        // The same provider reference is never credited twice.
        $again = $service->topUpWallet($this->driver->id, 5, 'GCASH', 'GC-123');
        $this->assertTrue($again['duplicate']);
        $this->assertEquals(0.00, $wallet->fresh()->balance);
    }

    public function test_president_cash_in_api_for_members_only(): void
    {
        $wallet = $this->wallet(-8.00);
        $president = $this->user(UserRole::TODA_PRESIDENT, $this->terminal->toda_id);

        $this->actingAs($president, 'sanctum')->postJson("/api/v1/toda/drivers/{$this->driver->id}/wallet-credit", ['amount' => 100, 'reference' => 'OR-55'])
            ->assertOk()->assertJsonPath('balance', 92)->assertJsonPath('is_locked', false);
        $this->assertDatabaseHas('wallet_transactions', ['wallet_id' => $wallet->id, 'source' => 'TODA_CASH', 'reference_id' => $president->id, 'description' => 'TODA cash-in · ref OR-55']);

        $this->postJson("/api/v1/toda/drivers/{$this->driver->id}/wallet-credit", ['amount' => 10])->assertStatus(422);

        $outsider = $this->user(UserRole::DRIVER);
        $this->postJson("/api/v1/toda/drivers/{$outsider->id}/wallet-credit", ['amount' => 100])->assertNotFound();
    }

    public function test_toda_cash_in_is_capped_per_driver_over_24_hours(): void
    {
        config(['operations.toda_cash_in.driver_daily_limit' => 6000, 'operations.toda_cash_in.president_daily_limit' => 100000]);
        $wallet = $this->wallet(0);
        $president = $this->user(UserRole::TODA_PRESIDENT, $this->terminal->toda_id);
        $credit = fn (float $amount) => $this->actingAs($president, 'sanctum')->postJson("/api/v1/toda/drivers/{$this->driver->id}/wallet-credit", ['amount' => $amount]);

        $credit(5000)->assertOk();
        $credit(1500)->assertStatus(422)->assertJsonValidationErrors('amount')
            ->assertJsonPath('errors.amount.0', 'This driver can get at most ₱6,000.00 in TODA cash-ins in 24 hours. ₱1,000.00 is left.');
        $credit(1000)->assertOk()->assertJsonPath('balance', 6000);
        $credit(20)->assertStatus(422);
        $this->assertEquals(6000.00, $wallet->fresh()->balance);
        $this->assertSame(2, WalletTransaction::where('wallet_id', $wallet->id)->count());

        // Cash-ins older than 24 hours no longer count.
        $this->travel(25)->hours();
        $credit(5000)->assertOk()->assertJsonPath('balance', 11000);
    }

    public function test_toda_cash_in_is_capped_per_president_across_drivers_on_api_and_portal(): void
    {
        config(['operations.toda_cash_in.driver_daily_limit' => 100000, 'operations.toda_cash_in.president_daily_limit' => 6000]);
        $president = $this->user(UserRole::TODA_PRESIDENT, $this->terminal->toda_id);
        $other = $this->user(UserRole::DRIVER);
        DriverTodaMembership::create(['driver_id' => $other->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'S-2', 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        $otherWallet = DriverWallet::create(['driver_id' => $other->id, 'balance' => 0, 'is_locked' => false]);

        $this->actingAs($president, 'sanctum')->postJson("/api/v1/toda/drivers/{$this->driver->id}/wallet-credit", ['amount' => 5000])->assertOk();

        // The portal shares the same limit: ₱1,000 is left for this president, whichever driver.
        $this->actingAs($president)->from('/toda/wallet')->post("/toda/wallet/{$otherWallet->id}/credit", ['amount' => 1500])
            ->assertRedirect('/toda/wallet')->assertSessionHasErrors('amount');
        $this->assertEquals(0.00, $otherWallet->fresh()->balance);
        $this->actingAs($president)->post("/toda/wallet/{$otherWallet->id}/credit", ['amount' => 1000])->assertSessionHasNoErrors();
        $this->assertEquals(1000.00, $otherWallet->fresh()->balance);

        // Another president's limit is separate.
        $second = $this->user(UserRole::TODA_PRESIDENT, $this->terminal->toda_id);
        $this->actingAs($second, 'sanctum')->postJson("/api/v1/toda/drivers/{$other->id}/wallet-credit", ['amount' => 500])->assertOk();
    }

    public function test_toda_cash_in_routes_are_rate_limited(): void
    {
        config(['operations.toda_cash_in.driver_daily_limit' => 100000, 'operations.toda_cash_in.president_daily_limit' => 100000]);
        $president = $this->user(UserRole::TODA_PRESIDENT, $this->terminal->toda_id);
        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($president, 'sanctum')->postJson("/api/v1/toda/drivers/{$this->driver->id}/wallet-credit", ['amount' => 20])->assertOk();
        }
        $this->actingAs($president, 'sanctum')->postJson("/api/v1/toda/drivers/{$this->driver->id}/wallet-credit", ['amount' => 20])->assertStatus(429);
    }

    // --- GCash / Maya top-ups and webhooks -----------------------------------------------------

    public function test_driver_starts_a_top_up_that_the_signed_webhook_completes(): void
    {
        $wallet = $this->wallet(-20.00);

        $topUpId = $this->actingAs($this->driver, 'sanctum')->postJson('/api/v1/driver/wallet/topup', ['amount' => 150, 'provider' => 'GCASH'])
            ->assertCreated()->assertJsonPath('top_up.status', 'PENDING')->json('top_up.id');
        $this->assertEquals(-20.00, $wallet->fresh()->balance, 'nothing is credited before the webhook');

        $body = ['event' => 'payment.paid', 'reference_number' => 'GC-9001', 'amount' => 150, 'metadata' => ['type' => 'WALLET_TOPUP', 'id' => $topUpId]];
        $this->webhook($body)->assertOk()->assertJsonPath('status', 'PAID');

        $this->assertEquals(130.00, $wallet->fresh()->balance);
        $this->assertFalse($wallet->fresh()->is_locked);
        $this->assertSame('PAID', WalletTopup::find($topUpId)->status);

        // A replayed webhook changes nothing.
        $this->webhook($body)->assertOk()->assertJsonPath('message', 'Already processed.');
        $this->assertEquals(130.00, $wallet->fresh()->balance);
        $this->assertSame(1, WalletTransaction::where('type', 'TOP_UP')->count());

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->driver, 'sanctum')->getJson('/api/v1/driver/wallet')->assertOk()->assertJsonPath('balance', 130)->assertJsonPath('is_locked', false);
    }

    public function test_webhook_signature_is_required_and_checked_first(): void
    {
        $topUp = WalletTopup::create(['driver_id' => $this->driver->id, 'provider' => 'GCASH', 'amount' => 100, 'reference_number' => 'ITK-X']);
        $body = ['event' => 'payment.paid', 'reference_number' => 'GC-1', 'amount' => 100, 'metadata' => ['type' => 'WALLET_TOPUP', 'id' => $topUp->id]];

        $this->webhook($body, secret: 'wrong-secret')->assertStatus(401);
        $this->webhook($body, secret: null)->assertStatus(401);
        $this->webhook($body, 'maya')->assertStatus(503, 'Maya has no secret configured');
        $this->webhook($body, 'paypal')->assertNotFound();
        $this->assertSame('PENDING', $topUp->fresh()->status);
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_webhook_refuses_old_unstamped_or_replayed_requests(): void
    {
        $topUp = WalletTopup::create(['driver_id' => $this->driver->id, 'provider' => 'GCASH', 'amount' => 100, 'reference_number' => 'ITK-R']);
        $body = ['event' => 'payment.paid', 'reference_number' => 'GC-R', 'amount' => 100, 'metadata' => ['type' => 'WALLET_TOPUP', 'id' => $topUp->id]];
        $raw = json_encode($body);

        // Signed correctly, but captured 6 minutes ago (or stamped 6 minutes ahead).
        $this->webhook($body, sentAt: time() - 360)->assertStatus(401)->assertJsonPath('message', 'Webhook too old.');
        $this->webhook($body, sentAt: time() + 360)->assertStatus(401);
        // The old format: a signature over the body alone, with no timestamp.
        $this->sendSignedWebhook('gcash', $raw, '', hash_hmac('sha256', $raw, self::SECRET))->assertStatus(401);
        // A timestamp that is not the one that was signed.
        $ts = (string) time();
        $this->sendSignedWebhook('gcash', $raw, (string) (time() - 1), hash_hmac('sha256', $ts.'.'.$raw, self::SECRET))->assertStatus(401);
        $this->assertSame('PENDING', $topUp->fresh()->status);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'payment_webhook_rejected']);

        // A fresh request is acted on once; the exact same request sent again is only acknowledged.
        $sig = hash_hmac('sha256', $ts.'.'.$raw, self::SECRET);
        $this->sendSignedWebhook('gcash', $raw, $ts, $sig)->assertOk()->assertJsonPath('status', 'PAID');
        $this->sendSignedWebhook('gcash', $raw, $ts, $sig)->assertOk()->assertJsonPath('message', 'Already received.');
        $this->assertSame(1, WalletTransaction::where('type', 'TOP_UP')->count());
    }

    public function test_webhook_rejects_a_wrong_amount_and_records_failures(): void
    {
        $topUp = WalletTopup::create(['driver_id' => $this->driver->id, 'provider' => 'GCASH', 'amount' => 100, 'reference_number' => 'ITK-Y']);

        $this->webhook(['event' => 'payment.paid', 'reference_number' => 'GC-2', 'amount' => 1000, 'metadata' => ['type' => 'WALLET_TOPUP', 'id' => $topUp->id]])
            ->assertStatus(422);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'payment_webhook_amount_mismatch']);

        $this->webhook(['event' => 'payment.failed', 'reference_number' => 'GC-2', 'amount' => 100, 'metadata' => ['type' => 'WALLET_TOPUP', 'id' => $topUp->id]])
            ->assertOk()->assertJsonPath('status', 'FAILED');
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_webhook_marks_a_gcash_booking_payment_paid(): void
    {
        $trip = $this->completedTrip([45.00], 'GCASH');
        $payment = Payment::firstOrFail();

        $this->webhook(['event' => 'payment.paid', 'reference_number' => 'GC-RIDE-7', 'amount' => 45, 'metadata' => ['type' => 'BOOKING_PAYMENT', 'id' => $payment->id]])
            ->assertOk()->assertJsonPath('status', 'PAID');

        $this->assertSame('PAID', $payment->fresh()->status);
        $this->assertSame('GC-RIDE-7', $payment->fresh()->reference_number);
        $this->assertNotNull($payment->fresh()->paid_at);

        // Settling the trip leaves the e-wallet payment as it is (only cash is marked collected).
        $this->wallet(100);
        app(SettlementService::class)->settleTrip($trip);
        $this->assertSame('GC-RIDE-7', $payment->fresh()->reference_number);
    }
}
