<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Models\Booking;
use App\Models\DriverWallet;
use App\Models\FraudFlag;
use App\Models\GatewayPayment;
use App\Models\Payment;
use App\Models\Terminal;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WalletTopup;
use App\Services\Payments\GatewayPaymentService;
use App\Services\Payments\RidePaymentService;
use App\Services\SettlementService;
use App\Support\DriverBookingView;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Phase 33: GCash / Maya through PayMongo or Xendit, with the gateways' HTTP faked. */
class GatewayPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const PM_WEBHOOK = 'whsk_test_pm';

    private const XENDIT_TOKEN = 'xnd_cb_token';

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TripStatusChanged::class, TerminalQueueUpdated::class]);
        Http::preventStrayRequests();
        config(['services.payments.gateway' => 'paymongo',
            'services.payments.paymongo' => ['secret_key' => 'sk_test_pm', 'webhook_secret' => self::PM_WEBHOOK],
            'services.payments.xendit' => ['secret_key' => 'xnd_development_x', 'callback_token' => self::XENDIT_TOKEN]]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
    }

    protected function user(UserRole $role): User
    {
        return User::create(['full_name' => $role->value.' '.++$this->n, 'phone_number' => '+6390040000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role]);
    }

    /** A ride payment waiting to be paid, at this fare. */
    protected function ridePayment(float $fare = 85, string $method = 'GCASH'): Payment
    {
        $terminal = Terminal::firstOrFail();
        $driver = $this->user(UserRole::DRIVER);
        $vehicle = Vehicle::create(['driver_id' => $driver->id, 'plate_number' => 'GW-'.$this->n, 'mtop_number' => 'M', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);
        $trip = Trip::create(['toda_id' => $terminal->toda_id, 'terminal_id' => $terminal->id, 'driver_id' => $driver->id,
            'vehicle_id' => $vehicle->id, 'trip_type' => 'WERIDE', 'status' => 'IN_PROGRESS']);
        $p = $terminal->location;
        $b = Booking::create(['trip_id' => $trip->id, 'passenger_id' => $this->user(UserRole::PASSENGER)->id, 'trip_type' => 'WERIDE',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326),
            'calculated_fare' => $fare, 'boarding_pin' => '1111', 'share_token' => Str::random(64), 'status' => 'ACCEPTED']);

        return Payment::create(['booking_id' => $b->id, 'passenger_id' => $b->passenger_id, 'amount' => $fare, 'payment_method' => $method, 'status' => 'PENDING']);
    }

    protected function fakePayMongo(): void
    {
        Http::fake([
            'api.paymongo.com/v1/checkout_sessions' => Http::response(['data' => ['id' => 'cs_test_1', 'attributes' => ['checkout_url' => 'https://checkout.paymongo.com/cs_test_1']]]),
            'api.paymongo.com/v1/refunds' => Http::response(['data' => ['id' => 'ref_test_1']]),
        ]);
    }

    /** A PayMongo webhook signed like PayMongo signs it (te = test mode). */
    protected function payMongoWebhook(array $event, ?int $t = null, string $secret = self::PM_WEBHOOK)
    {
        $body = json_encode(['data' => ['attributes' => $event]]);
        $t ??= time();

        return $this->call('POST', '/api/v1/payments/gateway/paymongo/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_PAYMONGO_SIGNATURE' => "t={$t},te=".hash_hmac('sha256', $t.'.'.$body, $secret).',li=',
        ], $body);
    }

    protected function paidEvent(string $checkout, float $pesos): array
    {
        return ['type' => 'checkout_session.payment.paid', 'data' => ['id' => $checkout, 'attributes' => [
            'payments' => [['id' => 'pay_test_1', 'attributes' => ['amount' => (int) round($pesos * 100), 'status' => 'paid']]]]]];
    }

    public function test_a_ride_paid_through_paymongo_is_recorded_once(): void
    {
        $this->fakePayMongo();
        $payment = $this->ridePayment(85);

        $row = app(GatewayPaymentService::class)->start($payment, GatewayPayment::RIDE, 'GCASH', 85, 'iPasada ride');
        $this->assertSame('paymongo', $row->gateway);
        $this->assertSame('cs_test_1', $row->checkout_ref);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/checkout_sessions')
            && $r['data']['attributes']['line_items'][0]['amount'] === 8500
            && $r['data']['attributes']['payment_method_types'] === ['gcash']
            && $r['data']['attributes']['reference_number'] === $row->id
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('sk_test_pm:')));

        // Wrong signature, a stale timestamp and a wrong amount change nothing.
        $this->payMongoWebhook($this->paidEvent('cs_test_1', 85), secret: 'wrong')->assertStatus(401);
        $this->payMongoWebhook($this->paidEvent('cs_test_1', 85), t: time() - 3600)->assertStatus(401);
        $this->payMongoWebhook($this->paidEvent('cs_test_1', 80))->assertStatus(422);
        $this->assertSame('PENDING', $payment->fresh()->status);
        $this->assertSame(85.0, DriverBookingView::make($payment->booking->fresh())['cash_due']);   // not paid yet: cash

        $this->payMongoWebhook($this->paidEvent('cs_test_1', 85))->assertOk()->assertJson(['message' => 'Payment confirmed.']);
        $this->assertSame([85.0, 0.0], array_values(array_intersect_key(DriverBookingView::make($payment->booking->fresh()), ['paid_in_app' => 1, 'cash_due' => 1])));
        $this->payMongoWebhook($this->paidEvent('cs_test_1', 85))->assertOk()->assertJson(['message' => 'Already processed.']);

        $this->assertSame('PAID', $payment->fresh()->status);
        $this->assertSame('pay_test_1', $payment->fresh()->reference_number);
        $this->assertSame(['PAID', 'pay_test_1'], [$row->fresh()->status, $row->fresh()->payment_ref]);

        // Events iPasada does not use are acknowledged; unknown checkouts are refused.
        $this->payMongoWebhook(['type' => 'source.chargeable', 'data' => []])->assertOk()->assertJson(['message' => 'Ignored.']);
        $this->payMongoWebhook($this->paidEvent('cs_other', 85))->assertStatus(404);
    }

    public function test_a_driver_top_up_through_xendit_credits_the_wallet(): void
    {
        config(['services.payments.gateway' => 'xendit']);
        Http::fake(['api.xendit.co/ewallets/charges' => Http::response(['id' => 'ewc_1', 'actions' => ['mobile_web_checkout_url' => 'https://ewallet.xendit.co/ewc_1']])]);
        $driver = $this->user(UserRole::DRIVER);
        $topUp = WalletTopup::create(['driver_id' => $driver->id, 'provider' => 'MAYA', 'amount' => 200, 'status' => 'PENDING']);

        $row = app(GatewayPaymentService::class)->start($topUp, GatewayPayment::TOPUP, 'MAYA', 200, 'Wallet top-up');
        Http::assertSent(fn (HttpRequest $r) => $r['channel_code'] === 'PH_PAYMAYA' && $r['amount'] == 200 && $r['reference_id'] === $row->id);

        $hook = fn (string $token, string $status = 'SUCCEEDED') => $this->postJson('/api/v1/payments/gateway/xendit/webhook',
            ['event' => 'ewallet.capture', 'data' => ['id' => 'ewc_1', 'status' => $status, 'capture_amount' => 200]],
            ['x-callback-token' => $token]);

        $hook('wrong')->assertStatus(401);
        $this->assertSame('PENDING', $topUp->fresh()->status);
        $hook(self::XENDIT_TOKEN)->assertOk();
        $hook(self::XENDIT_TOKEN)->assertOk()->assertJson(['message' => 'Already processed.']);

        $this->assertSame('PAID', $topUp->fresh()->status);
        $this->assertEquals(200, (float) DriverWallet::where('driver_id', $driver->id)->value('balance'), 'credited once');
    }

    public function test_a_failed_checkout_leaves_the_ride_payable_in_cash(): void
    {
        $this->fakePayMongo();
        $payment = $this->ridePayment(60);
        $row = app(GatewayPaymentService::class)->start($payment, GatewayPayment::RIDE, 'GCASH', 60, 'iPasada ride');

        $this->payMongoWebhook(['type' => 'payment.failed', 'data' => ['id' => 'pay_x', 'attributes' => [
            'amount' => 6000, 'metadata' => ['checkout_session_id' => 'cs_test_1']]]])->assertOk();

        $this->assertSame('FAILED', $row->fresh()->status);
        $this->assertSame('PENDING', $payment->fresh()->status);
    }

    public function test_unknown_or_unconfigured_gateways_are_refused(): void
    {
        $this->postJson('/api/v1/payments/gateway/stripe/webhook', [])->assertNotFound();
        config(['services.payments.xendit.callback_token' => '']);
        $this->postJson('/api/v1/payments/gateway/xendit/webhook', [])->assertStatus(503);

        $this->get('/pay/done')->assertOk()->assertSee('Payment sent');
        $this->get('/pay/failed')->assertOk()->assertSee('Nothing was charged');
    }

    /** Phase 33.3: unpaid at drop-off becomes cash; paid late, or for a ride not taken, goes back. */
    public function test_unpaid_rides_become_cash_and_rides_not_taken_are_refunded(): void
    {
        $this->fakePayMongo();
        $rides = app(RidePaymentService::class);

        // Unpaid at drop-off: paid to the driver in cash.
        $payment = $this->ridePayment(70);
        $this->assertNotNull($rides->checkoutFor($payment->booking));
        $this->complete($payment);
        $this->assertSame(['CASH', 'PAID'], [$payment->fresh()->payment_method, $payment->fresh()->status]);

        // The GCash payment then lands anyway: it is refunded at once and the cash stays.
        $this->payMongoWebhook($this->paidEvent('cs_test_1', 70))->assertOk();
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/refunds') && $r['data']['attributes']['amount'] === 7000
            && $r['data']['attributes']['payment_id'] === 'pay_test_1');
        $row = GatewayPayment::where('checkout_ref', 'cs_test_1')->first();
        $this->assertSame(['REFUNDED', 'PAID'], [$row->status, $payment->fresh()->status]);
        $this->assertStringContainsString('paid in cash', $row->refunds()->value('reason'));
    }

    public function test_a_no_show_gets_the_online_fare_back(): void
    {
        Http::fake([
            'api.paymongo.com/v1/checkout_sessions' => Http::response(['data' => ['id' => 'cs_ns', 'attributes' => ['checkout_url' => 'https://x.test/cs_ns']]]),
            'api.paymongo.com/v1/refunds' => Http::response(['data' => ['id' => 'ref_ns']]),
        ]);
        $payment = $this->ridePayment(90, 'MAYA');
        app(RidePaymentService::class)->checkoutFor($payment->booking);
        $this->payMongoWebhook($this->paidEvent('cs_ns', 90))->assertOk();
        $this->assertSame('PAID', $payment->fresh()->status);

        app(RidePaymentService::class)->releaseUnridden($payment->booking, 'Passenger was marked a no-show.');

        $this->assertSame('REFUNDED', $payment->fresh()->status);
        $this->assertEquals(90, (float) GatewayPayment::where('checkout_ref', 'cs_ns')->value('refunded_amount'));
        $this->assertNull(app(RidePaymentService::class)->checkoutFor($payment->booking), 'nothing left to pay');
    }

    public function test_the_fare_sheet_offers_gcash_only_with_a_gateway(): void
    {
        $this->assertTrue(app(RidePaymentService::class)->available());
        config(['services.payments.paymongo.secret_key' => '']);
        $this->assertFalse(app(RidePaymentService::class)->available());
        $this->assertNull(app(RidePaymentService::class)->checkoutFor($this->ridePayment()->booking));
    }

    protected function complete(Payment $payment): void
    {
        $booking = $payment->booking;
        $booking->update(['status' => 'COMPLETED']);
        $booking->trip->update(['status' => 'COMPLETED', 'completed_at' => now()]);
        app(SettlementService::class)->settleTrip($booking->trip->fresh());
    }

    /** Phase 33.5: a driver tops up by GCash or Maya from the app. */
    public function test_a_driver_tops_up_online_from_the_app(): void
    {
        Http::fake(['api.paymongo.com/v1/checkout_sessions' => Http::sequence()
            ->push(['data' => ['id' => 'cs_test_1', 'attributes' => ['checkout_url' => 'https://checkout.paymongo.com/cs_test_1']]])
            ->push(['errors' => [['detail' => 'Service unavailable']]], 503)]);
        $driver = $this->user(UserRole::DRIVER);
        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/wallet')->assertOk()
            ->assertJsonPath('online_top_up.available', true)->assertJsonPath('online_top_up.min', 20);

        $res = $this->postJson('/api/v1/driver/wallet/topup', ['amount' => 300, 'provider' => 'GCASH'])->assertCreated()
            ->assertJsonPath('checkout_url', 'https://checkout.paymongo.com/cs_test_1');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/checkout_sessions') && $r['data']['attributes']['line_items'][0]['amount'] === 30000);

        $this->payMongoWebhook($this->paidEvent('cs_test_1', 300))->assertOk();
        $this->assertSame('PAID', WalletTopup::find($res->json('top_up.id'))->status);
        $this->assertEquals(300, (float) DriverWallet::where('driver_id', $driver->id)->value('balance'));

        // The gateway is down: the top-up fails cleanly and nothing is pending.
        $this->postJson('/api/v1/driver/wallet/topup', ['amount' => 100, 'provider' => 'MAYA'])->assertStatus(503)->assertJsonPath('reason', 'GATEWAY_UNAVAILABLE');
        $this->assertSame(0, WalletTopup::where('driver_id', $driver->id)->where('status', 'PENDING')->count());
    }

    /** Phase 33.6: the daily match saves fees and flags what does not match. */
    public function test_the_daily_match_flags_mismatches_and_saves_fees(): void
    {
        $this->travelTo(now()->setTime(7, 0));
        config(['services.payments.xendit.secret_key' => '']);   // only PayMongo is in use here
        $day = now()->subDay()->setTime(12, 0);
        $pm = fn (string $id, int $centavos, int $fee = 0) => ['id' => $id, 'attributes' => ['status' => 'paid', 'amount' => $centavos, 'fee' => $fee,
            'paid_at' => $day->getTimestamp(), 'created_at' => $day->getTimestamp()]];
        Http::fake([
            'api.paymongo.com/v1/payments*' => Http::response(['has_more' => false, 'data' => [$pm('pay_ok', 8500, 190), $pm('pay_diff', 5000), $pm('pay_unknown', 10000)]]),
            'api.paymongo.com/v1/refunds' => Http::response(['errors' => [['detail' => 'Refund window closed']]], 400),
        ]);
        $row = function (string $ref, float $amount, string $paymentStatus = 'PAID') use ($day) {
            $payment = $this->ridePayment($amount);
            $payment->update(['status' => $paymentStatus]);

            return GatewayPayment::create(['gateway' => 'paymongo', 'purpose' => 'RIDE', 'payable_type' => $payment->getMorphClass(), 'payable_id' => $payment->id,
                'method' => 'GCASH', 'amount' => $amount, 'status' => 'PAID', 'checkout_ref' => 'cs_'.$ref, 'payment_ref' => $ref, 'paid_at' => $day]);
        };
        $ok = $row('pay_ok', 85);
        $row('pay_diff', 60);
        $row('pay_missing', 40);
        $owed = $row('pay_owed', 30, 'FAILED');     // a no-show whose automatic refund did not go through
        $owed->update(['paid_at' => now()->subDays(3)]);

        $this->artisan('itrike:payments:match')->expectsOutputToContain('1 matched, 4 to review.')->assertSuccessful();

        $this->assertEquals(1.90, (float) $ok->fresh()->fee);
        $issues = FraudFlag::where('type', 'PAYMENT_MISMATCH')->pluck('evidence')->pluck('issue')->sort()->values()->all();
        $this->assertSame(['AMOUNT_DIFFERS', 'NOT_SETTLED', 'REFUND_OWED', 'UNKNOWN_PAYMENT'], $issues);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/refunds') && $r['data']['attributes']['payment_id'] === 'pay_owed');

        // Running again updates the same flags instead of adding new ones.
        $this->artisan('itrike:payments:match')->assertSuccessful();
        $this->assertSame(4, FraudFlag::count());

        $admin = $this->user(UserRole::SUPER_ADMIN);
        $this->actingAs($admin)->get('/admin/fraud')->assertOk()->assertSee('Online payment does not match')
            ->assertSee('matches no ride, top-up or invoice')->assertSee('is still owed back');
    }

    /** Phase 33.7: a passenger links Maya through Xendit; rides are then paid from it, until unlinked. */
    public function test_a_passenger_links_and_unlinks_a_wallet(): void
    {
        // PayMongo cannot link wallets: the screen says so.
        $payment = $this->ridePayment(75, 'MAYA');
        $passenger = $payment->passenger;
        $this->actingAs($passenger, 'sanctum')->getJson('/api/v1/me/wallet-links')->assertOk()->assertJsonPath('available', false);
        $this->postJson('/api/v1/me/wallet-links', ['method' => 'MAYA'])->assertStatus(422);

        config(['services.payments.gateway' => 'xendit']);
        Http::fake([
            'api.xendit.co/v2/payment_methods' => Http::response(['id' => 'pm-maya-1', 'status' => 'PENDING', 'actions' => [['action' => 'AUTH', 'url' => 'https://link.xendit.co/pm-maya-1', 'url_type' => 'WEB']]]),
            'api.xendit.co/v2/payment_methods/pm-maya-1/expire' => Http::response(['id' => 'pm-maya-1', 'status' => 'EXPIRED']),
            'api.xendit.co/ewallets/charges' => Http::response(['id' => 'ewc_linked', 'actions' => null]),
        ]);
        $this->getJson('/api/v1/me/wallet-links')->assertJsonPath('available', true)->assertJsonPath('links', []);
        $linkId = $this->postJson('/api/v1/me/wallet-links', ['method' => 'MAYA'])->assertCreated()
            ->assertJsonPath('auth_url', 'https://link.xendit.co/pm-maya-1')->assertJsonPath('link.status', 'PENDING')->json('link.id');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v2/payment_methods') && $r['reusability'] === 'MULTIPLE_USE'
            && $r['ewallet']['channel_code'] === 'PAYMAYA' && $r['reference_id'] === $linkId);

        $hook = fn (array $body, string $token = self::XENDIT_TOKEN) => $this->postJson('/api/v1/payments/gateway/xendit/webhook', $body, ['x-callback-token' => $token]);
        $activated = ['event' => 'payment_method.activated', 'data' => ['id' => 'pm-maya-1', 'status' => 'ACTIVE', 'ewallet' => ['account' => ['account_details' => '+639171234567']]]];
        $hook($activated, 'wrong')->assertStatus(401);
        $hook($activated)->assertOk();
        $this->getJson('/api/v1/me/wallet-links')->assertJsonPath('links.0.status', 'ACTIVE')->assertJsonPath('links.0.account_hint', '••••4567');
        $this->assertDatabaseMissing('wallet_links', ['account_hint' => '+639171234567']);
        $this->postJson('/api/v1/me/wallet-links', ['method' => 'MAYA'])->assertStatus(422);   // already linked

        // A Maya ride is now charged from the linked account: no checkout page to open.
        $row = app(RidePaymentService::class)->checkoutFor($payment->booking);
        $this->assertNull($row->checkout_url);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/ewallets/charges') && $r['checkout_method'] === 'TOKENIZED_PAYMENT'
            && $r['payment_method_id'] === 'pm-maya-1' && $r['channel_code'] === 'PH_PAYMAYA');
        $hook(['event' => 'ewallet.capture', 'data' => ['id' => 'ewc_linked', 'status' => 'SUCCEEDED', 'capture_amount' => 75]])->assertOk();
        $this->assertSame('PAID', $payment->fresh()->status);

        // Unlinking ends it at Xendit too; someone else cannot unlink it.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user(UserRole::PASSENGER), 'sanctum')->deleteJson("/api/v1/me/wallet-links/{$linkId}")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->actingAs($passenger, 'sanctum')->deleteJson("/api/v1/me/wallet-links/{$linkId}")->assertOk()->assertJsonPath('link.status', 'ENDED');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v2/payment_methods/pm-maya-1/expire'));
        $this->getJson('/api/v1/me/wallet-links')->assertJsonPath('links', []);
        $this->get('/pay/linked')->assertSee('Account linked');
    }
}
