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
use App\Models\PassengerProfile;
use App\Models\PassengerVoucher;
use App\Models\PromoCode;
use App\Models\Referral;
use App\Models\RewardPointEntry;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Town;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WalletTransaction;
use App\Services\RewardBudgetService;
use App\Services\RewardService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Phase 23: points, promo codes and referrals, and who pays for the discount. */
class PassengerRewardsTest extends TestCase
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
        $d = User::create(['full_name' => 'Driver '.++$this->n, 'phone_number' => '+6390050000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'RW'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'RW-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (300 + $this->n).'-RWD', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n, 'is_active' => true]);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => 1, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);

        return $d;
    }

    private function passenger(string $name = 'Liza Ramos'): User
    {
        $p = User::create(['full_name' => $name, 'phone_number' => '+6390050000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $p->id, 'kyc_tier' => 'TIER_2_VERIFIED']);

        return $p;
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    private function book(User $passenger, array $extra = []): TestResponse
    {
        $t = $this->terminal->location;
        $key = (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$passenger->id.':'.hash('sha256', $key);

        return $this->as($passenger)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', $extra + [
            'trip_type' => 'IRIDE', 'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.03, 'dropoff_longitude' => $t->longitude, 'payment_method' => 'CASH',
            'booker_latitude' => $t->latitude + 0.002, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
        ]);
    }

    /** Accept, board, drop off and complete: the whole ride. Returns the driver. */
    private function ride(Booking $booking): User
    {
        $offer = DispatchLog::where('booking_id', $booking->id)->whereNull('outcome')->firstOrFail();
        $driver = User::findOrFail($offer->driver_id);
        $this->as($driver)->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk();
        $booking->refresh()->update(['status' => 'BOARDED']);
        $booking->trip->update(['status' => 'IN_PROGRESS']);
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff")->assertOk();
        $this->postJson("/api/v1/driver/trips/{$booking->trip_id}/complete")->assertOk();

        return $driver;
    }

    private function bookAndRide(User $passenger, array $extra = []): array
    {
        $this->driver();
        $res = $this->book($passenger, $extra)->assertCreated();
        $booking = Booking::findOrFail($res->json('booking.id'));

        return [$booking, $this->ride($booking), $res];
    }

    public function test_points_are_earned_per_ride_and_spent_on_a_fare_paid_back_to_the_driver(): void
    {
        $liza = $this->passenger();
        $this->bookAndRide($liza);
        $this->as($liza)->getJson('/api/v1/passenger/rewards')->assertOk()->assertJsonPath('points.balance', 10)->assertJsonPath('points.worth', 0);

        // Not enough points yet: nothing is booked.
        $this->driver();
        $this->book($liza, ['use_points' => true])->assertStatus(422)->assertJsonPath('reason', 'REWARD_UNAVAILABLE');
        $this->assertSame(1, Booking::count());

        RewardPointEntry::create(['passenger_id' => $liza->id, 'points' => 100, 'reason' => 'ADJUST', 'note' => 'Test']);
        $res = $this->book($liza, ['use_points' => true])->assertCreated()->assertJsonPath('booking.reward_discount', 10)->assertJsonPath('booking.reward_points', 100);
        $booking = Booking::findOrFail($res->json('booking.id'));
        $full = (float) $res->json('fare.total');
        $this->assertEqualsWithDelta($full - 10, (float) $booking->calculated_fare, 0.001);
        $this->assertEqualsWithDelta($full - 10, (float) $booking->payments()->value('amount'), 0.001);
        $this->as($liza)->getJson('/api/v1/passenger/rewards')->assertJsonPath('points.balance', 10);

        // A cancelled ride gives the points back.
        $this->postJson("/api/v1/passenger/bookings/{$booking->id}/cancel")->assertOk();
        $this->getJson('/api/v1/passenger/rewards')->assertJsonPath('points.balance', 110);

        // Completed: iPasada pays the ₱10 to the driver, and commission is on the full fare.
        [$booking, $driver] = $this->bookAndRide($liza, ['use_points' => true]);
        $tx = WalletTransaction::where('type', 'REWARD_CREDIT')->where('reference_id', $booking->id)->firstOrFail();
        $this->assertSame(10.0, (float) $tx->amount);
        $this->assertEqualsWithDelta($full, (float) CommissionRecord::where('driver_id', $driver->id)->value('gross_fare'), 0.001);
        $this->as($liza)->getJson('/api/v1/passenger/rewards')->assertJsonPath('points.balance', 20);
        $this->as($driver)->getJson('/api/v1/driver/earnings')->assertJsonPath('totals.fares', $full);
    }

    public function test_promo_codes_are_claimed_once_used_on_one_ride_and_given_back_on_cancel(): void
    {
        $admin = User::create(['full_name' => 'Ana Admin', 'phone_number' => '+639005999999', 'password' => 'unused-password', 'role' => UserRole::ADMIN]);
        $this->actingAs($admin)->get('/admin/promos')->assertOk()->assertSee('No promo codes yet');
        $this->post('/admin/promos', ['code' => 'fiesta20', 'description' => 'Fiesta treat', 'type' => 'AMOUNT', 'amount_off' => 20, 'max_uses' => 1, 'valid_days' => 30])->assertSessionHasNoErrors();
        $this->post('/admin/promos', ['code' => 'HALF', 'description' => 'Half off', 'type' => 'PERCENT', 'percent_off' => 50, 'valid_days' => 30])->assertSessionHasErrors('max_off');
        $this->post('/admin/promos', ['code' => 'FIESTA20', 'description' => 'Again', 'type' => 'AMOUNT', 'amount_off' => 5, 'valid_days' => 30])->assertSessionHasErrors('code');
        $this->post('/admin/promos', ['code' => 'FIRST', 'description' => 'First ride', 'type' => 'PERCENT', 'percent_off' => 50, 'max_off' => 15, 'new_riders_only' => 1, 'valid_days' => 7])->assertSessionHasNoErrors();
        $this->get('/admin/promos')->assertSee('FIESTA20')->assertSee('₱20 off');

        $liza = $this->passenger();
        $this->as($liza)->postJson('/api/v1/passenger/rewards/promo', ['code' => 'nope'])->assertStatus(422)->assertJsonValidationErrors('code');
        $voucherId = $this->postJson('/api/v1/passenger/rewards/promo', ['code' => ' fiesta20 '])->assertCreated()->json('voucher.id');
        $this->postJson('/api/v1/passenger/rewards/promo', ['code' => 'FIESTA20'])->assertStatus(422)->assertJsonPath('message', 'You already added this promo code.');
        $ben = $this->passenger('Ben Cruz');
        $this->as($ben)->postJson('/api/v1/passenger/rewards/promo', ['code' => 'FIESTA20'])->assertStatus(422)->assertJsonPath('message', 'This promo code has been used up.');
        // Someone else's voucher cannot be used.
        $this->driver();
        $this->book($ben, ['voucher_id' => $voucherId])->assertStatus(422);
        // Points and a voucher together are refused.
        $this->book($liza, ['voucher_id' => $voucherId, 'use_points' => true])->assertStatus(422)->assertJsonValidationErrors('voucher_id');

        $res = $this->book($liza, ['voucher_id' => $voucherId])->assertCreated();
        $full = (float) $res->json('fare.total');
        $this->assertEqualsWithDelta(min(20, $full), $res->json('booking.reward_discount'), 0.001);
        $this->assertSame('RESERVED', PassengerVoucher::find($voucherId)->status);
        $this->getJson('/api/v1/passenger/rewards')->assertJsonCount(0, 'vouchers');
        $this->postJson('/api/v1/passenger/bookings/'.$res->json('booking.id').'/cancel')->assertOk();
        $this->assertSame('AVAILABLE', PassengerVoucher::find($voucherId)->status);

        [$booking] = $this->bookAndRide($liza, ['voucher_id' => $voucherId]);
        $this->assertSame('USED', PassengerVoucher::find($voucherId)->status);
        $this->assertTrue(WalletTransaction::where('type', 'REWARD_CREDIT')->where('reference_id', $booking->id)->exists());
        $this->driver();
        $this->book($liza, ['voucher_id' => $voucherId])->assertStatus(422)->assertJsonPath('message', 'This voucher can no longer be used.');

        // A first-ride promo is refused after a completed ride.
        $this->as($liza)->postJson('/api/v1/passenger/rewards/promo', ['code' => 'FIRST'])->assertStatus(422)->assertJsonPath('message', 'This promo is for first rides only.');
        $this->as($ben)->postJson('/api/v1/passenger/rewards/promo', ['code' => 'FIRST'])->assertCreated()->assertJsonPath('voucher.description', '50% off, up to ₱15');

        // Stopped by an admin: no new claims.
        $this->app['auth']->forgetGuards();
        $first = PromoCode::where('code', 'FIRST')->firstOrFail();
        $this->actingAs($admin)->post("/admin/promos/{$first->id}/toggle")->assertSessionHas('status');
        $this->as($this->passenger('Cora Diaz'))->postJson('/api/v1/passenger/rewards/promo', ['code' => 'FIRST'])->assertStatus(422);
    }

    public function test_a_referral_gives_both_friends_a_voucher_after_the_first_ride(): void
    {
        $ana = $this->passenger('Ana Santos');
        $code = $this->as($ana)->getJson('/api/v1/passenger/rewards')->assertOk()->assertJsonPath('referral.can_enter_code', true)->json('referral.code');
        $this->assertMatchesRegularExpression('/^ANAS[A-Z0-9]{4}$/', $code);
        $this->postJson('/api/v1/passenger/rewards/referral', ['code' => $code])->assertStatus(422);   // own code

        $ben = $this->passenger('Ben Cruz');
        $this->as($ben)->postJson('/api/v1/passenger/rewards/referral', ['code' => 'WRONG1'])->assertStatus(422);
        $this->postJson('/api/v1/passenger/rewards/referral', ['code' => strtolower($code)])->assertCreated();
        $this->postJson('/api/v1/passenger/rewards/referral', ['code' => $code])->assertStatus(422);
        $this->getJson('/api/v1/passenger/rewards')->assertJsonPath('referral.entered', true)->assertJsonPath('referral.can_enter_code', false);
        // Ana cannot then use Ben's code.
        $benCode = $this->getJson('/api/v1/passenger/rewards')->json('referral.code');
        $this->as($ana)->postJson('/api/v1/passenger/rewards/referral', ['code' => $benCode])->assertStatus(422)->assertJsonPath('message', 'You invited this friend, so you cannot use their code.');

        $this->bookAndRide($ben);
        $this->assertSame('REWARDED', Referral::firstOrFail()->status);
        $this->as($ana)->getJson('/api/v1/passenger/rewards')->assertJsonCount(1, 'vouchers')->assertJsonPath('vouchers.0.amount_off', 10)
            ->assertJsonPath('vouchers.0.label', 'For inviting Ben')->assertJsonPath('referral.rewarded', 1);
        $this->as($ben)->getJson('/api/v1/passenger/rewards')->assertJsonCount(1, 'vouchers')->assertJsonPath('vouchers.0.label', 'Welcome gift from Ana');
        // A second ride gives nothing more.
        $this->bookAndRide($ben);
        $this->assertSame(1, PassengerVoucher::where('passenger_id', $ana->id)->count());

        // Over the monthly cap: the friend still gets theirs, the inviter does not.
        SystemConfiguration::where('key', 'REFERRAL_MONTHLY_CAP')->update(['value' => '1']);
        $cora = $this->passenger('Cora Diaz');
        $this->as($cora)->postJson('/api/v1/passenger/rewards/referral', ['code' => $code])->assertCreated();
        $this->bookAndRide($cora);
        $this->assertSame('CAPPED', Referral::where('referred_id', $cora->id)->value('status'));
        $this->assertSame(1, PassengerVoucher::where('passenger_id', $ana->id)->count());
        $this->assertSame(1, PassengerVoucher::where('passenger_id', $cora->id)->count());

        // Too late: after 14 days a code cannot be added.
        $dina = $this->passenger('Dina Lim');
        $this->travel(15)->days();
        $this->as($dina)->postJson('/api/v1/passenger/rewards/referral', ['code' => $code])->assertStatus(422);
    }

    /** Phase 38.4 */
    public function test_a_used_up_discount_budget_stops_new_rewards_but_honours_what_is_held(): void
    {
        config(['mail.default' => 'array', 'operations.alerts.email' => 'ops@example.test', 'operations.alerts.always' => true]);
        SystemConfiguration::updateOrCreate(['key' => 'REWARD_MONTHLY_BUDGET'], ['value' => '20']);
        PromoCode::create(['code' => 'XMAS', 'description' => 'Christmas', 'amount_off' => 5, 'valid_days' => 30, 'is_active' => true, 'starts_at' => now()]);
        $liza = $this->passenger();
        RewardPointEntry::create(['passenger_id' => $liza->id, 'points' => 200, 'reason' => 'ADJUST', 'note' => 'Test']);
        $held = PassengerVoucher::create(['passenger_id' => $liza->id, 'source' => 'PROMO', 'label' => 'Held', 'amount_off' => 5, 'expires_at' => now()->addDays(10)]);
        $this->assertFalse(app(RewardBudgetService::class)->reached('DISCOUNTS', 'Sample Municipality'));

        [$booking] = $this->bookAndRide($liza, ['use_points' => true]);
        $this->assertSame(20.0, (float) $booking->fresh()->reward_discount);
        $this->assertSame(20.0, RewardBudgetService::spent('DISCOUNTS'));
        $this->assertTrue(app(RewardBudgetService::class)->reached('DISCOUNTS', 'Sample Municipality'));
        $this->assertFalse(RewardPointEntry::where('booking_id', $booking->id)->where('reason', 'EARN')->exists(), 'No new points once the budget is used.');
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'reward_budget_100']);

        // New promo claims stop; the voucher Liza already holds still works.
        $this->as($liza)->postJson('/api/v1/passenger/rewards/promo', ['code' => 'XMAS'])->assertStatus(422)
            ->assertJsonPath('message', 'Promos are paused for the rest of the month. Try again on the 1st.');
        $this->bookAndRide($liza, ['voucher_id' => $held->id]);
        $this->assertSame('USED', $held->fresh()->status);

        $admin = User::create(['full_name' => 'Ana Admin', 'phone_number' => '+639005999999', 'password' => 'unused-password', 'role' => UserRole::ADMIN]);
        $this->withoutVite()->actingAs($admin)->get('/admin/promos')->assertOk()->assertSee('Monthly budget for passenger discounts')->assertSee('Used up');

        // A town budget counts only that town's rides.
        Town::updateOrCreate(['name' => 'Sample Municipality'], ['status' => 'ACTIVE', 'settings' => ['REWARD_MONTHLY_BUDGET' => '100']]);
        $this->assertSame(25.0, RewardBudgetService::spent('DISCOUNTS', 'Sample Municipality'));
        $this->assertSame(0.0, RewardBudgetService::spent('DISCOUNTS', 'Other Town'));
        SystemConfiguration::where('key', 'REWARD_MONTHLY_BUDGET')->update(['value' => '0']);
        $this->assertFalse(app(RewardBudgetService::class)->reached('DISCOUNTS', 'Sample Municipality'));
        Town::where('name', 'Sample Municipality')->update(['settings' => ['REWARD_MONTHLY_BUDGET' => '25']]);
        $this->assertTrue(app(RewardBudgetService::class)->reached('DISCOUNTS', 'Sample Municipality'));
        $this->assertFalse(app(RewardBudgetService::class)->reached('DISCOUNTS', 'Other Town'));

        // The month is the Philippine month: a ride at 9 pm on the 31st counts in December.
        Booking::whereKey($booking->id)->update(['dropped_off_at' => Carbon::parse('2026-12-31 21:00', 'Asia/Manila')]);
        $this->assertSame(25.0, RewardBudgetService::spent('DISCOUNTS', null, Carbon::parse('2026-12-31 23:59', 'Asia/Manila')));
        $this->assertSame(0.0, RewardBudgetService::spent('DISCOUNTS', null, Carbon::parse('2027-01-01 00:00', 'Asia/Manila')));

        // A new month starts fresh.
        $this->travelTo(Carbon::parse('2027-01-01 08:00:00', 'Asia/Manila'));
        $this->as($liza)->postJson('/api/v1/passenger/rewards/promo', ['code' => 'XMAS'])->assertCreated();
    }

    /** Phase 38.5 */
    public function test_points_expire_oldest_first_after_twelve_months_with_a_reminder(): void
    {
        $liza = $this->passenger();
        $entry = fn (int $points, string $reason, string $at) => RewardPointEntry::forceCreate(['passenger_id' => $liza->id, 'points' => $points, 'reason' => $reason, 'note' => 'Test', 'created_at' => Carbon::parse($at, 'Asia/Manila'), 'updated_at' => Carbon::parse($at, 'Asia/Manila')]);
        $entry(100, 'EARN', '2025-11-01 10:00');    // expires 2026-11-01
        $entry(-60, 'REDEEM', '2026-02-01 10:00');  // used the oldest first: 40 of these left
        $entry(50, 'EARN', '2025-12-20 10:00');     // expires 2026-12-20, inside the reminder window
        $entry(30, 'EARN', '2026-06-01 10:00');
        $rewards = app(RewardService::class);
        $this->assertSame(40, $rewards->pointsExpiring($liza->id));

        $this->artisan('itrike:rewards:expire-points')->assertSuccessful()->expectsOutput('40 points expired; 1 passengers reminded.');
        $this->assertSame(80, $rewards->pointsBalance($liza->id));
        $this->assertDatabaseHas('reward_point_entries', ['passenger_id' => $liza->id, 'points' => -40, 'reason' => 'EXPIRE']);
        $this->as($liza)->getJson('/api/v1/passenger/rewards')->assertOk()->assertJsonPath('points.balance', 80)
            ->assertJsonPath('points.expiry_months', 12)->assertJsonPath('points.expiring.points', 50)
            ->assertJsonPath('points.expiring.on', Carbon::parse('2026-12-20 10:00', 'Asia/Manila')->toIso8601String());

        // Running again takes nothing more off and does not remind twice.
        $this->artisan('itrike:rewards:expire-points')->expectsOutput('0 points expired; 0 passengers reminded.');
        $this->travelTo(Carbon::parse('2026-12-21 08:00', 'Asia/Manila'));
        $this->artisan('itrike:rewards:expire-points')->expectsOutput('50 points expired; 0 passengers reminded.');
        $this->assertSame(30, $rewards->pointsBalance($liza->id));

        // Using points on a ride and cancelling it gives them back without making them young again.
        $ben = $this->passenger('Ben Cruz');
        RewardPointEntry::forceCreate(['passenger_id' => $ben->id, 'points' => 100, 'reason' => 'EARN', 'note' => 'Test', 'created_at' => Carbon::parse('2025-12-01 10:00', 'Asia/Manila'), 'updated_at' => now()]);
        RewardPointEntry::create(['passenger_id' => $ben->id, 'points' => -100, 'reason' => 'REDEEM', 'note' => 'Used on a ride']);
        RewardPointEntry::create(['passenger_id' => $ben->id, 'points' => 100, 'reason' => 'REFUND', 'note' => 'Ride did not happen']);
        $this->assertSame(100, $rewards->pointsExpiring($ben->id));
        $this->assertSame(100, $rewards->expirePoints($ben->id));
        $this->assertSame(0, $rewards->pointsBalance($ben->id));
        $this->assertSame(0, $rewards->pointsExpiring($ben->id));

        // 0 turns expiry off.
        SystemConfiguration::updateOrCreate(['key' => 'REWARD_POINTS_EXPIRY_MONTHS'], ['value' => '0']);
        $this->travelTo(Carbon::parse('2027-07-01 08:00', 'Asia/Manila'));
        $this->assertSame(0, $rewards->pointsExpiring($liza->id));
        $this->getJson('/api/v1/passenger/rewards')->assertJsonPath('points.expiring', null);
    }
}
