<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Exceptions\PitakaException;
use App\Models\Booking;
use App\Models\FraudFlag;
use App\Models\GatewayPayment;
use App\Models\MoneyAdjustment;
use App\Models\PassengerWallet;
use App\Models\PassengerWalletEntry;
use App\Models\PassengerWalletHold;
use App\Models\Payment;
use App\Models\PitakaTopup;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\User;
use App\Services\MoneyAdjustmentService;
use App\Services\PitakaService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Phase 45: Pitaka, the passenger wallet. */
class PitakaTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TripStatusChanged::class, TerminalQueueUpdated::class]);
        Http::preventStrayRequests();
        config(['services.payments.gateway' => 'paymongo',
            'services.payments.paymongo' => ['secret_key' => 'sk_test_pm', 'webhook_secret' => self::PM_WEBHOOK]]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->turnOn();
    }

    private const PM_WEBHOOK = 'whsk_test_pm';

    /** Each checkout gets its own id: cs_pitaka_1, cs_pitaka_2, ... */
    protected function fakePayMongo(): void
    {
        $n = 0;
        Http::fake(['api.paymongo.com/v1/checkout_sessions' => function () use (&$n) {
            $id = 'cs_pitaka_'.++$n;

            return Http::response(['data' => ['id' => $id, 'attributes' => ['checkout_url' => "https://checkout.paymongo.com/{$id}"]]]);
        }]);
    }

    /** A PayMongo webhook signed like PayMongo signs it. */
    protected function webhook(array $event)
    {
        $body = json_encode(['data' => ['attributes' => $event]]);
        $t = time();

        return $this->call('POST', '/api/v1/payments/gateway/paymongo/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_PAYMONGO_SIGNATURE' => "t={$t},te=".hash_hmac('sha256', $t.'.'.$body, self::PM_WEBHOOK).',li=',
        ], $body);
    }

    protected function paid(string $checkout, float $pesos, string $payRef = 'pay_pitaka_1'): array
    {
        return ['type' => 'checkout_session.payment.paid', 'data' => ['id' => $checkout, 'attributes' => [
            'payments' => [['id' => $payRef, 'attributes' => ['amount' => (int) round($pesos * 100), 'status' => 'paid']]]]]];
    }

    protected function startTopup(User $p, int $amount = 100, array $extra = [])
    {
        return $this->actingAs($p)->postJson('/api/v1/passenger/pitaka/topup', $extra + ['amount' => $amount, 'method' => 'GCASH', 'no_cash_out' => true]);
    }

    protected function turnOn(string $key = PitakaService::SWITCH, string $value = '1'): void
    {
        SystemConfiguration::where('key', $key)->update(['value' => $value]);
    }

    protected function user(UserRole $role = UserRole::PASSENGER): User
    {
        return User::create(['full_name' => $role->value.' '.++$this->n, 'phone_number' => '+6390050000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role]);
    }

    /** A booking waiting for a driver. */
    protected function booking(User $passenger, float $fare = 40): Booking
    {
        $terminal = Terminal::firstOrFail();
        $p = $terminal->location;

        return Booking::create(['toda_id' => $terminal->toda_id, 'passenger_id' => $passenger->id, 'trip_type' => 'IRIDE',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326),
            'calculated_fare' => $fare, 'boarding_pin' => '1111', 'share_token' => Str::random(64), 'status' => 'PENDING']);
    }

    protected function pitaka(): PitakaService
    {
        return app(PitakaService::class);
    }

    protected function topUp(User $passenger, float $amount, ?string $ref = null): void
    {
        $this->pitaka()->credit($passenger->id, $amount, 'CREDIT', 'Test credit', null, $ref);
    }

    public function test_a_credit_with_the_same_reference_counts_once(): void
    {
        $p = $this->user();
        $first = $this->pitaka()->credit($p->id, 100, 'TOP_UP', 'GCash top-up', null, 'TOPUP:abc');
        $again = $this->pitaka()->credit($p->id, 100, 'TOP_UP', 'GCash top-up', null, 'TOPUP:abc');

        $this->assertFalse($first['duplicate']);
        $this->assertTrue($again['duplicate']);
        $this->assertSame($first['entry']->id, $again['entry']->id);
        $this->assertSame(100.0, (float) $this->pitaka()->wallet($p)->balance);
        $this->assertSame(1, PassengerWalletEntry::count());
    }

    public function test_entries_are_never_changed_or_deleted(): void
    {
        $p = $this->user();
        $this->topUp($p, 50);
        $entry = PassengerWalletEntry::firstOrFail();

        try {
            $entry->update(['amount' => 5000]);
            $this->fail('An entry was changed.');
        } catch (\LogicException) {
        }
        try {
            $entry->delete();
            $this->fail('An entry was deleted.');
        } catch (\LogicException) {
        }
        $this->assertSame(50.0, (float) $entry->fresh()->amount);
    }

    public function test_the_database_refuses_a_balance_below_zero_or_more_held_than_there_is(): void
    {
        $wallet = $this->pitaka()->wallet($this->user());

        foreach ([['balance' => -1], ['balance' => 10, 'held' => 20]] as $bad) {
            try {
                DB::transaction(fn () => PassengerWallet::whereKey($wallet->id)->update($bad));
                $this->fail('The database accepted '.json_encode($bad));
            } catch (QueryException) {
            }
        }
        $this->assertSame(0.0, (float) $wallet->fresh()->balance);
    }

    public function test_a_fare_is_held_then_taken_at_most_the_held_amount(): void
    {
        $p = $this->user();
        $this->topUp($p, 100);
        $booking = $this->booking($p, 40);

        DB::transaction(fn () => $this->pitaka()->hold($booking, 40));
        $wallet = $this->pitaka()->wallet($p);
        $this->assertSame(40.0, (float) $wallet->held);
        $this->assertSame(60.0, $wallet->available());

        // The fare went up at drop-off: Pitaka pays what was held, the rest is cash.
        $this->assertSame(40.0, $this->pitaka()->capture($booking, 55));
        $this->assertSame(40.0, $this->pitaka()->capture($booking, 55));   // once only
        $wallet->refresh();
        $this->assertSame(60.0, (float) $wallet->balance);
        $this->assertSame(0.0, (float) $wallet->held);
        $this->assertSame('CAPTURED', PassengerWalletHold::firstOrFail()->status);
        $this->assertSame(-40.0, (float) PassengerWalletEntry::where('type', 'RIDE_FARE')->value('amount'));
    }

    public function test_a_lower_fare_takes_only_the_fare_and_frees_the_rest(): void
    {
        $p = $this->user();
        $this->topUp($p, 100);
        $booking = $this->booking($p, 40);
        DB::transaction(fn () => $this->pitaka()->hold($booking, 40));

        $this->assertSame(30.0, $this->pitaka()->capture($booking, 30));
        $wallet = $this->pitaka()->wallet($p);
        $this->assertSame(70.0, (float) $wallet->balance);
        $this->assertSame(0.0, (float) $wallet->held);
    }

    public function test_a_released_fare_comes_back_once(): void
    {
        $p = $this->user();
        $this->topUp($p, 50);
        $booking = $this->booking($p, 40);
        DB::transaction(fn () => $this->pitaka()->hold($booking, 40));

        $this->pitaka()->release($booking);
        $this->pitaka()->release($booking);
        $this->assertSame(0.0, $this->pitaka()->capture($booking, 40));   // released fares are not taken

        $wallet = $this->pitaka()->wallet($p);
        $this->assertSame(50.0, (float) $wallet->balance);
        $this->assertSame(0.0, (float) $wallet->held);
        $this->assertSame(0, PassengerWalletEntry::where('type', 'RIDE_FARE')->count());
    }

    public function test_a_hold_is_refused_when_short_frozen_or_switched_off(): void
    {
        $p = $this->user();
        $this->topUp($p, 30);

        $reasons = [];
        $try = function (float $fare) use ($p, &$reasons) {
            try {
                DB::transaction(fn () => $this->pitaka()->hold($this->booking($p, $fare), $fare));
            } catch (PitakaException $e) {
                $reasons[] = $e->reason;
            }
        };

        $try(40);                                                          // ₱30 is not enough
        $this->pitaka()->wallet($p)->update(['is_frozen' => true]);
        $try(20);
        $this->pitaka()->wallet($p)->update(['is_frozen' => false]);
        $this->turnOn(value: '0');
        $try(20);

        $this->assertSame([PitakaException::SHORT, PitakaException::FROZEN, PitakaException::OFF], $reasons);
        $this->assertSame(0, PassengerWalletHold::count());
        $this->assertSame(0.0, (float) $this->pitaka()->wallet($p)->held);
    }

    public function test_two_rides_cannot_spend_the_same_pesos(): void
    {
        $p = $this->user();
        $this->topUp($p, 50);

        DB::transaction(fn () => $this->pitaka()->hold($this->booking($p, 40), 40));
        $this->expectException(PitakaException::class);
        DB::transaction(fn () => $this->pitaka()->hold($this->booking($p, 40), 40));
    }

    public function test_an_admin_debit_never_takes_held_money(): void
    {
        $p = $this->user();
        $this->topUp($p, 50);
        DB::transaction(fn () => $this->pitaka()->hold($this->booking($p, 40), 40));

        $this->expectException(PitakaException::class);
        $this->pitaka()->debit($p->id, 20, 'Correction');
    }

    public function test_the_passenger_sees_their_balance_and_history(): void
    {
        $p = $this->user();
        $this->topUp($p, 100);
        $booking = $this->booking($p, 40);
        DB::transaction(fn () => $this->pitaka()->hold($booking, 40));
        $this->travel(1)->minutes();
        $this->pitaka()->capture($booking, 40);

        $this->actingAs($p)->getJson('/api/v1/passenger/pitaka')->assertOk()
            ->assertJson(['enabled' => true, 'balance' => 60, 'held' => 0, 'available' => 60, 'is_frozen' => false])
            ->assertJsonPath('entries.0.type', 'RIDE_FARE')
            ->assertJsonPath('entries.0.booking_id', $booking->id)
            ->assertJsonPath('entries.1.type', 'CREDIT');

        $this->actingAs($this->user(UserRole::DRIVER))->getJson('/api/v1/passenger/pitaka')->assertForbidden();
    }

    public function test_a_top_up_is_credited_once_after_the_gateway_confirms_it(): void
    {
        $this->turnOn(PitakaService::TOPUP_SWITCH);
        $this->fakePayMongo();
        $p = $this->user();

        $res = $this->startTopup($p, 100)->assertCreated()
            ->assertJsonPath('checkout_url', 'https://checkout.paymongo.com/cs_pitaka_1')
            ->assertJsonPath('topup.status', 'PENDING');
        $topupId = $res->json('topup.id');
        $this->assertSame(GatewayPayment::PITAKA_TOPUP, GatewayPayment::firstOrFail()->purpose);
        $this->assertSame(0.0, (float) $this->pitaka()->wallet($p)->balance);   // nothing until confirmed

        $this->webhook($this->paid('cs_pitaka_1', 100))->assertOk();
        $this->webhook($this->paid('cs_pitaka_1', 100))->assertOk()->assertJson(['message' => 'Already processed.']);

        $this->assertSame(100.0, (float) $this->pitaka()->wallet($p)->balance);
        $this->assertSame(1, PassengerWalletEntry::where('type', 'TOP_UP')->count());
        $this->actingAs($p)->getJson("/api/v1/passenger/pitaka/topups/{$topupId}")->assertOk()->assertJsonPath('topup.status', 'PAID');
        $this->actingAs($this->user())->getJson("/api/v1/passenger/pitaka/topups/{$topupId}")->assertNotFound();
    }

    public function test_a_failed_top_up_credits_nothing(): void
    {
        $this->turnOn(PitakaService::TOPUP_SWITCH);
        $this->fakePayMongo();
        $p = $this->user();
        $this->startTopup($p, 50)->assertCreated();

        $this->webhook(['type' => 'payment.failed', 'data' => ['id' => 'pay_x', 'attributes' => [
            'amount' => 5000, 'metadata' => ['checkout_session_id' => 'cs_pitaka_1']]]])->assertOk();

        $this->assertSame('FAILED', PitakaTopup::firstOrFail()->status);
        $this->assertSame(0.0, (float) $this->pitaka()->wallet($p)->balance);
    }

    public function test_a_top_up_needs_the_switch_a_set_amount_and_the_no_cash_out_notice(): void
    {
        $this->fakePayMongo();
        $p = $this->user();

        $this->startTopup($p)->assertStatus(422)->assertJsonPath('reason', PitakaException::OFF);   // top-up still off
        $this->turnOn(PitakaService::TOPUP_SWITCH);
        $this->startTopup($p, 75)->assertStatus(422)->assertJsonPath('reason', PitakaException::NOT_ALLOWED);
        $this->startTopup($p, 100, ['no_cash_out' => false])->assertStatus(422)->assertJsonValidationErrors('no_cash_out');
        $this->pitaka()->wallet($p)->update(['is_frozen' => true]);
        $this->startTopup($p)->assertStatus(422)->assertJsonPath('reason', PitakaException::FROZEN);

        $this->assertSame(0, PitakaTopup::count());
        Http::assertNothingSent();
    }

    public function test_top_ups_stop_at_the_balance_and_daily_limits(): void
    {
        $this->turnOn(PitakaService::TOPUP_SWITCH);
        $this->turnOn('PITAKA_MAX_BALANCE', '700');
        $this->turnOn('PITAKA_DAILY_TOPUP_LIMIT', '600');
        $this->fakePayMongo();
        $p = $this->user();

        $this->startTopup($p, 500)->assertCreated();                  // an open checkout counts too
        $this->startTopup($p, 200)->assertStatus(422)->assertJsonPath('reason', PitakaException::LIMIT);   // ₱600 a day
        $this->startTopup($p, 100)->assertCreated();

        $q = $this->user();
        $this->topUp($q, 650);
        $this->startTopup($q, 100)->assertStatus(422)->assertJsonPath('reason', PitakaException::LIMIT);   // over ₱700 held
        $this->startTopup($q, 50)->assertCreated();
    }

    public function test_a_confirmed_payment_over_the_limit_is_still_credited_and_flagged(): void
    {
        $this->turnOn(PitakaService::TOPUP_SWITCH);
        $this->fakePayMongo();
        $p = $this->user();
        $this->startTopup($p, 500)->assertCreated();
        $this->turnOn('PITAKA_MAX_BALANCE', '300');   // lowered while the checkout was open

        $this->webhook($this->paid('cs_pitaka_1', 500))->assertOk();

        $this->assertSame(500.0, (float) $this->pitaka()->wallet($p)->balance);
        $flag = FraudFlag::where('type', 'PITAKA')->firstOrFail();
        $this->assertSame($p->id, $flag->user_id);
        $this->assertSame('OVER_MAX_BALANCE', $flag->evidence['issue']);

        $this->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create())
            ->get('/admin/fraud')->assertOk()->assertSee('Pitaka over a limit or used unusually')->assertSee('over the ₱300 limit');
    }

    public function test_a_fare_raised_at_drop_off_is_paid_in_cash_for_the_rest(): void
    {
        $p = $this->user();
        $this->topUp($p, 100);
        $booking = $this->booking($p, 40);
        DB::transaction(function () use ($booking) {
            Payment::create(['booking_id' => $booking->id, 'passenger_id' => $booking->passenger_id, 'amount' => 40, 'payment_method' => 'PITAKA', 'status' => 'PENDING']);
            $this->pitaka()->hold($booking, 40);
        });
        $booking->update(['calculated_fare' => 55]);

        $this->assertSame(40.0, $this->pitaka()->payAtDropOff($booking));
        $this->assertSame(40.0, $this->pitaka()->payAtDropOff($booking));   // once only

        $this->assertSame(['CASH' => 15.0, 'PITAKA' => 40.0], Payment::where('booking_id', $booking->id)->orderBy('payment_method')
            ->pluck('amount', 'payment_method')->map(fn ($a) => (float) $a)->all());
        $this->assertSame(60.0, (float) $this->pitaka()->wallet($p)->balance);
    }

    /** A completed ride with its paid fare. */
    protected function paidRide(User $p, string $method, float $fare = 40): Payment
    {
        $booking = $this->booking($p, $fare);
        $booking->update(['status' => 'COMPLETED']);

        return Payment::create(['booking_id' => $booking->id, 'passenger_id' => $p->id, 'amount' => $fare, 'payment_method' => $method, 'status' => 'PAID', 'paid_at' => now()]);
    }

    public function test_a_fare_paid_with_pitaka_is_refunded_into_pitaka(): void
    {
        $p = $this->user();
        $payment = $this->paidRide($p, 'PITAKA');
        $admin = User::factory()->role(UserRole::ADMIN)->create();

        $this->actingAs($admin)->get("/admin/rides/{$payment->booking_id}")->assertOk()->assertSee('paid with Pitaka')->assertDontSee('name="refund_to"', false);
        // Asking for the original account changes nothing: Pitaka fares go back to Pitaka.
        $this->post("/admin/rides/{$payment->booking_id}/refund", ['reason' => 'Driver took the wrong route', 'refund_to' => 'SOURCE'])->assertSessionHas('status');

        $this->assertSame('REFUNDED', $payment->fresh()->status);
        $this->assertSame(40.0, (float) $this->pitaka()->wallet($p)->balance);
        $entry = PassengerWalletEntry::where('type', 'REFUND')->firstOrFail();
        $this->assertDatabaseHas('money_adjustments', ['payment_id' => $payment->id, 'refund_to' => 'PITAKA', 'pitaka_entry_id' => $entry->id, 'status' => 'APPLIED']);
        $this->get("/admin/rides/{$payment->booking_id}")->assertSee('refunded to the passenger', false);
    }

    public function test_a_gcash_fare_can_be_refunded_into_pitaka_without_the_gateway(): void
    {
        Http::fake();
        $p = $this->user();
        $payment = $this->paidRide($p, 'GCASH');
        GatewayPayment::create(['gateway' => 'paymongo', 'purpose' => 'RIDE', 'payable_type' => $payment->getMorphClass(), 'payable_id' => $payment->id,
            'method' => 'GCASH', 'amount' => 40, 'status' => 'PAID', 'checkout_ref' => 'cs_r', 'payment_ref' => 'pay_r', 'paid_at' => now()]);

        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create())
            ->get("/admin/rides/{$payment->booking_id}")->assertSee('name="refund_to"', false)->assertSee('Back to GCash');
        $this->post("/admin/rides/{$payment->booking_id}/refund", ['reason' => 'Charged twice for the same ride', 'refund_to' => 'PITAKA'])->assertSessionHas('status');

        Http::assertNothingSent();
        $this->assertSame(40.0, (float) $this->pitaka()->wallet($p)->balance);
        $this->assertSame('REFUNDED', $payment->fresh()->status);
    }

    public function test_a_large_refund_waits_for_a_second_admin_and_is_credited_once(): void
    {
        SystemConfiguration::where('key', 'MONEY_APPROVAL_THRESHOLD')->update(['value' => '30']);
        $p = $this->user();
        $payment = $this->paidRide($p, 'PITAKA');
        $first = User::factory()->role(UserRole::ADMIN)->create();
        $second = User::factory()->role(UserRole::ADMIN)->create();

        $this->actingAs($first)->post("/admin/rides/{$payment->booking_id}/refund", ['reason' => 'Driver never arrived at pickup'])->assertSessionHas('status');
        $this->assertSame(0.0, (float) $this->pitaka()->wallet($p)->balance);   // waiting

        $adjustment = MoneyAdjustment::firstOrFail();
        $this->actingAs($second)->post("/admin/adjustments/{$adjustment->id}/approve")->assertSessionHas('status');
        $this->post("/admin/adjustments/{$adjustment->id}/approve");
        $this->assertSame(40.0, (float) $this->pitaka()->wallet($p)->balance);
        $this->assertSame(1, PassengerWalletEntry::where('type', 'REFUND')->count());
    }

    public function test_admins_can_credit_and_debit_a_pitaka_with_a_reason(): void
    {
        $p = $this->user();
        $money = app(MoneyAdjustmentService::class);
        $admin = User::factory()->role(UserRole::ADMIN)->create();

        $a = $money->pitakaAdjustment($admin, $p->id, 'PITAKA_CREDIT', 25, 'Goodwill for a late driver', null);
        $this->assertSame('APPLIED', $a->fresh()->status);
        $this->assertSame(25.0, (float) $this->pitaka()->wallet($p)->balance);

        $money->pitakaAdjustment($admin, $p->id, 'PITAKA_DEBIT', 10, 'Correcting a double credit', null);
        $this->assertSame(15.0, (float) $this->pitaka()->wallet($p)->fresh()->balance);

        // Never below zero: the debit is refused and closed.
        $this->expectException(PitakaException::class);
        $money->pitakaAdjustment($admin, $p->id, 'PITAKA_DEBIT', 100, 'Too much taken out here', null);
    }

    public function test_the_portal_shows_adjusts_and_freezes_a_pitaka(): void
    {
        $p = $this->user();
        $this->topUp($p, 120);
        $admin = User::factory()->role(UserRole::ADMIN)->create();

        $this->actingAs($admin)->get('/admin/pitaka')->assertOk()->assertSee($p->full_name)->assertSee('₱120.00');
        $this->get("/admin/pitaka/{$p->id}")->assertOk()->assertSee('Test credit');
        $this->post("/admin/pitaka/{$p->id}/adjust", ['kind' => 'PITAKA_DEBIT', 'amount' => 20, 'reason' => 'Credited twice by mistake'])->assertSessionHas('status');
        $this->post("/admin/pitaka/{$p->id}/adjust", ['kind' => 'PITAKA_DEBIT', 'amount' => 101, 'reason' => 'More than what is there'])->assertSessionHasErrors('amount');
        $this->assertSame(100.0, (float) $this->pitaka()->wallet($p)->balance);

        $this->post("/admin/pitaka/{$p->id}/freeze", ['freeze_reason' => 'Someone else is using it'])->assertSessionHas('status');
        $this->get("/admin/pitaka/{$p->id}")->assertSee('Someone else is using it');
        try {
            $this->pitaka()->hold($this->booking($p), 40);
            $this->fail('A frozen Pitaka paid.');
        } catch (PitakaException $e) {
            $this->assertSame(PitakaException::FROZEN, $e->reason);
        }
        $this->post("/admin/pitaka/{$p->id}/unfreeze", ['freeze_reason' => 'Passenger got it back'])->assertSessionHas('status');
        $this->assertSame(40.0, (float) $this->pitaka()->hold($this->booking($p), 40)->amount);

        $this->actingAs($p)->get('/admin/pitaka')->assertForbidden();
        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'MARKETING']))->get('/admin/pitaka')->assertForbidden();
    }

    public function test_deleting_an_account_warns_about_the_balance_then_gives_it_up(): void
    {
        $p = $this->user();
        $p->update(['password' => 'right-password']);
        $this->topUp($p, 75);

        $this->actingAs($p)->deleteJson('/api/v1/me', ['password' => 'right-password'])->assertStatus(409)
            ->assertJson(['reason' => 'PITAKA_BALANCE', 'pitaka_balance' => 75]);
        $this->assertNotNull(User::find($p->id));

        $this->deleteJson('/api/v1/me', ['password' => 'right-password', 'forfeit_pitaka' => true])->assertOk();
        $this->assertSame(0.0, (float) PassengerWallet::where('passenger_id', $p->id)->value('balance'));
        $this->assertSame(-75.0, (float) PassengerWalletEntry::where('type', 'FORFEIT')->value('amount'));
    }

    public function test_the_daily_check_flags_wrong_books_lost_topups_and_many_refunds(): void
    {
        $good = $this->user();
        $this->topUp($good, 50);
        $this->pitaka()->hold($this->booking($good), 40);
        $wrong = $this->user();
        $this->topUp($wrong, 50);
        PassengerWallet::where('passenger_id', $wrong->id)->update(['balance' => 500]);
        $lost = $this->user();
        $topup = PitakaTopup::create(['passenger_id' => $lost->id, 'amount' => 100, 'method' => 'GCASH', 'status' => 'PENDING']);
        GatewayPayment::create(['gateway' => 'paymongo', 'purpose' => GatewayPayment::PITAKA_TOPUP, 'payable_type' => $topup->getMorphClass(), 'payable_id' => $topup->id,
            'method' => 'GCASH', 'amount' => 100, 'status' => 'PAID', 'checkout_ref' => 'cs_lost', 'payment_ref' => 'pay_lost', 'paid_at' => now()]);
        $refunds = $this->user();
        foreach (range(1, 3) as $i) {
            $this->pitaka()->credit($refunds->id, 30, 'REFUND', 'Refund '.$i);
        }

        $this->artisan('itrike:pitaka:check', ['--date' => now('Asia/Manila')->toDateString()])->assertSuccessful();

        $found = FraudFlag::where('type', 'PITAKA')->get()->mapWithKeys(fn ($f) => [$f->user_id => $f->evidence['issue']]);
        $this->assertEquals([$wrong->id => 'BOOKS_DIFFER', $lost->id => 'TOPUP_NOT_CREDITED', $refunds->id => 'MANY_REFUNDS'], $found->all());
        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create())->get('/admin/fraud')->assertOk()->assertSee('never reached this Pitaka');
    }
}
