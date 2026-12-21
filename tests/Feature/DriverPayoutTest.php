<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverPayout;
use App\Models\DriverPayoutLine;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\FraudFlag;
use App\Models\SystemConfiguration;
use App\Models\Toda;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\DriverPayoutService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Phase 45.8: the weekly cash payout of fares, through the TODA. */
class DriverPayoutTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Toda $toda;

    private User $admin;

    private User $president;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        SystemConfiguration::where('key', DriverPayoutService::SWITCH)->update(['value' => '1']);
        $this->toda = Toda::firstOrFail();
        $this->admin = User::factory()->role(UserRole::ADMIN)->create();
        $this->president = User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $this->toda->id]);
        $this->at('2026-12-09 10:00');   // a Wednesday
    }

    private function at(string $manila): void
    {
        $this->travelTo(Carbon::parse($manila, 'Asia/Manila'));
    }

    private function driver(float $balance = 0): User
    {
        $d = User::create(['full_name' => 'Payout Driver '.++$this->n, 'phone_number' => '+6390080000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'PO'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->toda->id, 'body_number' => 'PO-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        DriverWallet::create(['driver_id' => $d->id, 'balance' => $balance, 'is_locked' => false]);

        return $d;
    }

    private function move(User $d, float $amount, string $type = 'TRIP_PAYOUT'): void
    {
        $w = DriverWallet::where('driver_id', $d->id)->firstOrFail();
        $w->update(['balance' => (float) $w->balance + $amount]);
        WalletTransaction::create(['wallet_id' => $w->id, 'amount' => $amount, 'type' => $type, 'source' => 'SYSTEM', 'description' => 'Test']);
    }

    private function balance(User $d): float
    {
        return (float) DriverWallet::where('driver_id', $d->id)->value('balance');
    }

    private function line(User $d, string $status): DriverPayoutLine
    {
        return DriverPayoutLine::where('driver_id', $d->id)->where('status', $status)->firstOrFail();
    }

    /** Monday's list, approved, with the cash sent to the TODA. */
    private function monday(string $manila = '2026-12-14 05:00'): DriverPayout
    {
        $this->at($manila);
        $this->artisan('itrike:payouts:prepare')->assertSuccessful();
        $payout = DriverPayout::orderByDesc('period_to')->firstOrFail();
        $this->actingAs($this->admin)->post("/admin/payouts/{$payout->id}/approve")->assertSessionHasNoErrors();
        $due = app(DriverPayoutService::class)->stillToSend($this->toda->id);
        if ($due > 0) {
            $this->post("/admin/payouts/{$payout->id}/todas/{$this->toda->id}/send", ['amount' => $due, 'reference' => 'OR-1'])->assertSessionHasNoErrors();
        }

        return $payout;
    }

    private function pay(User $d, float $amount)
    {
        return $this->actingAs($this->president)->post('/toda/payouts/'.$this->line($d, 'READY')->id.'/paid', ['amount' => $amount]);
    }

    public function test_a_fare_is_paid_in_cash_the_next_week_and_leaves_the_wallet_once(): void
    {
        $d = $this->driver(50);                 // his own top-up
        $this->move($d, 200);
        $this->move($d, -20, 'COMMISSION_DEDUCTION');
        $payout = $this->monday();
        $this->assertSame(['2026-12-07', '2026-12-13'], [$payout->period_from->toDateString(), $payout->period_to->toDateString()]);

        $this->actingAs($this->admin)->get('/admin/payouts')->assertOk()->assertSee('Dec 7 to 13, 2026');
        $this->get("/admin/payouts/{$payout->id}")->assertOk()->assertSee($d->full_name)->assertSee('₱200.00');
        $this->actingAs($this->president)->get('/toda/payouts')->assertOk()->assertSee('₱200.00');
        $line = $this->line($d, 'READY');
        $this->pay($d, 200)->assertSessionHasNoErrors();
        $this->post("/toda/payouts/{$line->id}/paid", ['amount' => 200])->assertSessionHasErrors('payout');
        $this->assertSame(30.0, $this->balance($d));     // only the fare left; the top-up stays
        $this->assertSame(1, WalletTransaction::where('type', 'CASH_PAYOUT')->count());

        $this->actingAs($d)->getJson('/api/v1/driver/payouts')->assertOk()->assertJsonPath('payouts.0.status', 'PAID')->assertJsonPath('payouts.0.amount', 200);
        $this->postJson("/api/v1/driver/payouts/{$line->id}/confirm")->assertOk()->assertJson(['status' => 'CONFIRMED']);
        $this->actingAs($this->driver())->postJson("/api/v1/driver/payouts/{$line->id}/confirm")->assertNotFound();
    }

    public function test_a_week_runs_monday_to_sunday_in_manila_and_is_listed_once(): void
    {
        $d = $this->driver();
        $this->at('2026-12-13 23:59');
        $this->move($d, 100);
        $this->at('2026-12-14 00:01');          // the next week, though still Sunday in UTC
        $this->move($d, 40);

        $this->at('2026-12-14 05:00');
        $this->artisan('itrike:payouts:prepare');
        $this->artisan('itrike:payouts:prepare');
        $this->assertSame(1, DriverPayout::count());
        $this->assertSame(100.0, (float) $this->line($d, 'READY')->amount);

        // The server was down for a week: the next list covers both, so no fare is lost.
        $this->at('2026-12-28 05:00');
        $this->artisan('itrike:payouts:prepare');
        $new = $this->line($d, 'READY');
        $this->assertSame([40.0, 100.0, 140.0], [(float) $new->fares, (float) $new->carried, (float) $new->amount]);
        $this->assertSame('2026-12-14', $new->payout->period_from->toDateString());
    }

    public function test_nothing_is_listed_while_payouts_are_off(): void
    {
        SystemConfiguration::where('key', DriverPayoutService::SWITCH)->update(['value' => '0']);
        $this->move($this->driver(), 100);
        $this->at('2026-12-14 05:00');
        $this->artisan('itrike:payouts:prepare');
        $this->assertSame(0, DriverPayout::count());
    }

    public function test_commission_comes_off_and_topups_alone_are_never_paid(): void
    {
        $owes = $this->driver();
        $this->move($owes, -60, 'COMMISSION_DEDUCTION');
        $this->move($owes, 100);
        $topup = $this->driver(500);
        $this->monday();

        $this->assertSame(40.0, (float) $this->line($owes, 'READY')->amount);
        $this->assertSame(0, DriverPayoutLine::where('driver_id', $topup->id)->count());

        // More commission since Monday: the president pays the smaller amount, never below zero.
        $this->move($owes, -15, 'COMMISSION_DEDUCTION');
        $this->pay($owes, 40)->assertSessionHasErrors('payout');
        $this->pay($owes, 25)->assertSessionHasNoErrors();
        $this->assertSame(0.0, $this->balance($owes));
        $this->assertSame(15.0, app(DriverPayoutService::class)->cashAt($this->toda->id));   // comes off the next send
    }

    public function test_unclaimed_cash_moves_to_the_next_week_without_being_sent_twice(): void
    {
        $d = $this->driver();
        $this->move($d, 100);
        $this->monday();
        $this->at('2026-12-16 10:00');
        $this->move($d, 30);
        $this->at('2026-12-21 05:00');
        $this->artisan('itrike:payouts:prepare');

        $this->assertSame(130.0, (float) $this->line($d, 'READY')->amount);
        $this->assertSame(100.0, (float) $this->line($d, 'CARRIED')->amount);
        $this->assertSame(30.0, app(DriverPayoutService::class)->stillToSend($this->toda->id));
        $this->pay($d, 130)->assertSessionHasErrors('payout');   // not approved yet
        $this->monday('2026-12-21 08:00');
        $this->pay($d, 130)->assertSessionHasNoErrors();
        $this->assertSame([0.0, 0.0], [$this->balance($d), app(DriverPayoutService::class)->cashAt($this->toda->id)]);
    }

    public function test_an_open_fraud_flag_holds_the_payout_until_an_admin_releases_it(): void
    {
        $d = $this->driver();
        $this->move($d, 100);
        FraudFlag::create(['type' => 'FAKE_GPS', 'signal_key' => 'gps:'.$d->id, 'user_id' => $d->id, 'count' => 1, 'evidence' => [], 'status' => 'OPEN', 'last_seen_at' => now()]);
        $payout = $this->monday();
        $line = $this->line($d, 'HELD');
        $this->actingAs($this->admin)->get("/admin/payouts/{$payout->id}")->assertSee('Open fraud flag: Faked GPS');
        $this->actingAs($this->president)->post("/toda/payouts/{$line->id}/paid", ['amount' => 100])->assertSessionHasErrors('payout');
        $this->get('/toda/payouts')->assertOk()->assertSee('On hold by iPasada')->assertDontSee('Faked GPS');

        $this->actingAs($this->admin)->post("/admin/payout-lines/{$line->id}/release", ['note' => 'Checked the trips, GPS was fine'])->assertSessionHasNoErrors();
        $this->pay($d, 100)->assertSessionHasErrors('payout');   // cash not sent yet
        $this->actingAs($this->admin)->post("/admin/payouts/{$payout->id}/todas/{$this->toda->id}/send", ['amount' => 100, 'reference' => 'OR-2'])->assertSessionHasNoErrors();
        $this->pay($d, 100)->assertSessionHasNoErrors();
    }

    public function test_a_driver_who_got_nothing_can_say_so_and_is_paid_again(): void
    {
        $d = $this->driver();
        $this->move($d, 100);
        $this->monday();
        $line = $this->line($d, 'READY');
        $this->pay($d, 100);
        $this->actingAs($d)->postJson("/api/v1/driver/payouts/{$line->id}/dispute", ['note' => 'Wala pong inabot sa akin'])->assertOk();

        $this->actingAs($this->admin)->get('/admin/payouts')->assertSee('Wala pong inabot sa akin');
        $this->post("/admin/payout-lines/{$line->id}/resolve", ['outcome' => 'NOT_PAID', 'note' => 'President confirms he forgot'])->assertSessionHasNoErrors();
        $this->post("/admin/payout-lines/{$line->id}/resolve", ['outcome' => 'NOT_PAID', 'note' => 'President confirms he forgot'])->assertSessionHasErrors('payout');
        $this->assertSame(100.0, $this->balance($d));

        $this->pay($d, 100)->assertSessionHasNoErrors();
        $this->assertSame(0.0, $this->balance($d));
        $this->assertSame(2, WalletTransaction::where('type', 'CASH_PAYOUT')->count());
    }

    public function test_only_the_right_people_can_pay_and_approve(): void
    {
        $d = $this->driver();
        $this->move($d, 100);
        $payout = $this->monday();
        $line = $this->line($d, 'READY');
        $other = Toda::where('id', '!=', $this->toda->id)->first() ?? tap($this->toda->replicate(), fn (Toda $t) => $t->fill(['name' => 'Other TODA', 'code' => 'OTHR'])->save());
        $stranger = User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $other->id]);
        $this->actingAs($stranger)->post("/toda/payouts/{$line->id}/paid", ['amount' => 100])->assertForbidden();
        $this->post("/admin/payouts/{$payout->id}/approve")->assertForbidden();
        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'SUPPORT']))->get('/admin/payouts')->assertForbidden();
        $this->assertSame(100.0, $this->balance($d));
    }
}
