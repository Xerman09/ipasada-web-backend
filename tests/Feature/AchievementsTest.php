<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Models\Achievement;
use App\Models\Booking;
use App\Models\DriverConductAction;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\Errand;
use App\Models\PassengerVoucher;
use App\Models\RatingFeedback;
use App\Models\Referral;
use App\Models\RewardPointEntry;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\Trip;
use App\Models\User;
use App\Models\UserAchievement;
use App\Models\Vehicle;
use App\Models\WalletTransaction;
use App\Services\AchievementService;
use App\Services\RewardBudgetService;
use App\Services\RewardService;
use Database\Seeders\AchievementSeeder;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Phase 42: badges, their rewards (paid once, within the budget), and the portal page. */
class AchievementsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    private User $driver;

    private User $passenger;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TripStatusChanged::class, TerminalQueueUpdated::class]);
        $this->travelTo(Carbon::parse('2026-12-02 10:00', 'Asia/Manila'));
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class, AchievementSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $this->driver = $this->user(UserRole::DRIVER);
        DriverProfile::create(['user_id' => $this->driver->id, 'license_number' => 'AC1', 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $this->driver->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => '91', 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $this->driver->id, 'plate_number' => '801-ACH', 'mtop_number' => 'MA', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'CA', 'engine_number' => 'EA', 'is_active' => true]);
        $this->passenger = $this->user(UserRole::PASSENGER);
    }

    private function user(UserRole $role): User
    {
        return User::create(['full_name' => 'Person '.++$this->n, 'phone_number' => '+63900600'.str_pad((string) $this->n, 4, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role])->fresh();
    }

    private function launch(): void
    {
        SystemConfiguration::where('key', 'ACHIEVEMENTS_ENABLED')->firstOrFail()->update(['value' => '1']);
        $this->travel(1)->minutes();
    }

    private function ride(?User $passenger = null, ?\DateTimeInterface $droppedAt = null, array $extra = []): Booking
    {
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id,
            'vehicle_id' => $this->driver->vehicles()->value('id'), 'trip_type' => 'IRIDE', 'status' => $droppedAt ? 'COMPLETED' : 'IN_PROGRESS', 'started_at' => now()]);
        $p = $this->terminal->location;

        return Booking::create($extra + ['trip_id' => $trip->id, 'toda_id' => $this->terminal->toda_id, 'passenger_id' => ($passenger ?? $this->passenger)->id, 'trip_type' => 'IRIDE',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.02, $p->longitude, 4326),
            'calculated_fare' => 30, 'boarding_pin' => '1234', 'share_token' => Str::random(64),
            'status' => $droppedAt ? 'COMPLETED' : 'BOARDED', 'dropped_off_at' => $droppedAt]);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    private function dropOff(Booking $booking): void
    {
        $this->as($this->driver)->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff")->assertOk();
    }

    private function row(User $user, string $code): ?UserAchievement
    {
        return UserAchievement::where('user_id', $user->id)->whereRelation('achievement', 'code', $code)->first();
    }

    private function badge(array $response, string $name): array
    {
        return collect($response['badges'])->firstWhere('name', $name);
    }

    public function test_nothing_happens_while_badges_are_off(): void
    {
        $this->dropOff($this->ride());

        $this->assertSame(0, UserAchievement::count());
        $this->as($this->passenger)->getJson('/api/v1/me/achievements')->assertOk()->assertExactJson(['enabled' => false, 'earned' => 0, 'badges' => []]);
        $this->artisan('itrike:achievements:check')->assertSuccessful();
        $this->assertSame(0, UserAchievement::count());
    }

    public function test_the_tenth_ride_gives_the_badge_and_its_points_once(): void
    {
        foreach (range(1, 8) as $i) {
            $this->ride(droppedAt: now()->subDays($i));
        }
        $this->ride(droppedAt: now()->subDay(), extra: ['status' => 'CANCELLED']);
        $this->launch();

        $this->dropOff($this->ride());   // the 9th
        // The first ride was before launch day: the badge without its points.
        $this->assertTrue($this->row($this->passenger, 'FIRST_RIDE')->from_past_rides);
        $this->assertSame(0, RewardPointEntry::where('reason', 'ACHIEVEMENT')->count());
        $list = $this->as($this->passenger)->getJson('/api/v1/me/achievements')->assertOk()->assertJsonPath('earned', 1)->json();
        $this->assertSame([9, 10, null, '50 points', false], [$this->badge($list, 'Suki')['progress'], $this->badge($list, 'Suki')['target'], $this->badge($list, 'Suki')['earned_at'], $this->badge($list, 'Suki')['reward'], $this->badge($list, 'Suki')['is_new']]);
        $this->assertFalse($this->badge($list, 'First Ride')['is_new']);

        $this->dropOff($this->ride());   // the 10th
        $suki = $this->row($this->passenger, 'SUKI');
        $this->assertSame('PAID', $suki->reward_status);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->passenger->id, 'type' => 'ACHIEVEMENT', 'body' => 'You earned the “Suki” badge and 50 points.']);

        // Another ride, the daily check and opening the screen do not pay again.
        $this->dropOff($this->ride());
        app(AchievementService::class)->runDaily();
        $list = $this->as($this->passenger)->getJson('/api/v1/me/achievements')->json();
        $this->assertTrue($this->badge($list, 'Suki')['is_new']);
        $this->postJson('/api/v1/me/achievements/seen')->assertOk();
        $this->assertFalse($this->badge($this->getJson('/api/v1/me/achievements')->json(), 'Suki')['is_new']);
        $this->assertSame(50, (int) RewardPointEntry::where('reason', 'ACHIEVEMENT')->sum('points'));

        // The passenger can see and spend them: 50 from the badge, the rest from the three rides.
        $perRide = RewardService::setting('REWARD_POINTS_PER_RIDE');
        $rewards = $this->getJson('/api/v1/passenger/rewards')->assertOk()->assertJsonPath('points.balance', 50 + 3 * $perRide)->json();
        $this->assertContains('Badge: Suki', array_column($rewards['points']['history'], 'note'));

        $admin = $this->user(UserRole::ADMIN);
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->get('/admin/achievements')->assertOk()->assertSee('Suki')->assertSee('cost so far: 50 points (₱5.00)', false);
    }

    public function test_a_badge_already_given_by_another_request_is_not_paid_again(): void
    {
        $this->launch();
        $this->ride(droppedAt: now());
        $service = app(AchievementService::class);
        $badge = Achievement::where('code', 'FIRST_RIDE')->firstOrFail();
        $row = UserAchievement::create(['user_id' => $this->passenger->id, 'achievement_id' => $badge->id]);
        $give = new \ReflectionMethod($service, 'give');

        $this->assertNotNull($give->invoke($service, $this->passenger, $badge, $row));
        $this->assertNull($give->invoke($service, $this->passenger, $badge, $row));   // still holds the old, unearned row
        $this->assertSame(20, (int) RewardPointEntry::where('reason', 'ACHIEVEMENT')->sum('points'));
    }

    public function test_walk_ins_do_not_count(): void
    {
        $this->launch();
        $this->dropOff($this->ride(extra: ['booking_channel' => 'DISPATCHER']));

        $this->assertSame(0, UserAchievement::where('user_id', $this->passenger->id)->count());
        $this->as($this->passenger)->getJson('/api/v1/me/achievements')->assertJsonPath('earned', 0);
    }

    public function test_passenger_badges_for_vouchers_weeks_errands_and_friends(): void
    {
        $this->launch();
        Achievement::where('code', 'CERTIFIED_PASAHERO')->update(['target' => 3]);
        $service = app(AchievementService::class);
        $at = fn (string $day) => Carbon::parse($day.' 09:00', 'Asia/Manila');

        $this->travelTo($at('2026-12-30'));
        // Weeks of Dec 7, 14 and 21 (Monday to Sunday), then the week of Dec 28.
        foreach (['2026-12-13', '2026-12-14', '2026-12-27'] as $day) {
            $this->ride(droppedAt: $at($day));
        }
        $service->check($this->passenger);
        $this->assertSame(3, $this->row($this->passenger, 'WEEKLY_RIDER')->progress);
        $this->assertNull($this->row($this->passenger, 'WEEKLY_RIDER')->earned_at);
        $voucher = PassengerVoucher::where('source', 'ACHIEVEMENT')->sole();
        $this->assertSame([20.0, 'Badge: Certified Pasahero'], [(float) $voucher->amount_off, $voucher->label]);
        $this->as($this->passenger)->getJson('/api/v1/passenger/rewards')->assertJsonPath('vouchers.0.label', 'Badge: Certified Pasahero');
        $this->ride(droppedAt: $at('2026-12-29'));
        $service->check($this->passenger);
        $this->assertNotNull($this->row($this->passenger, 'WEEKLY_RIDER')->earned_at);

        foreach (range(1, 5) as $i) {
            $b = $this->ride(droppedAt: now());
            Errand::create(['booking_id' => $b->id, 'kind' => 'PADALA', 'items' => 'Box', 'errand_fee' => 15]);
        }
        $service->check($this->passenger);
        $this->assertSame('PAID', $this->row($this->passenger, 'ERRAND_PRO')->reward_status);

        // A friend's first ride counts even when the monthly referral cap was reached.
        foreach (['REWARDED', 'CAPPED', 'PENDING'] as $status) {
            Referral::create(['referrer_id' => $this->passenger->id, 'referred_id' => $this->user(UserRole::PASSENGER)->id, 'status' => $status, 'rewarded_at' => $status === 'PENDING' ? null : now()]);
        }
        $service->check($this->passenger);
        $this->assertSame(2, $this->row($this->passenger, 'FRIEND_BRINGER')->progress);
        $friend = Referral::where('status', 'PENDING')->sole()->referred;
        $this->dropOff($this->ride($friend));   // their first ride: the badge goes to the one who invited
        $this->assertSame('NONE', $this->row($this->passenger, 'FRIEND_BRINGER')->reward_status);
        $this->assertNotNull($this->row($this->passenger, 'FRIEND_BRINGER')->earned_at);
    }

    public function test_a_driver_gets_wallet_credit_when_the_trip_is_done(): void
    {
        $this->launch();
        Achievement::where('code', 'FIRST_100')->update(['target' => 3]);
        // Three rides with one passenger in a day count as two.
        foreach (range(1, 3) as $i) {
            $this->ride(droppedAt: now());
        }
        $last = $this->ride($this->user(UserRole::PASSENGER));
        app(AchievementService::class)->check($this->driver);
        $this->assertNull($this->row($this->driver, 'FIRST_100'));   // on a trip: nothing is given
        $this->dropOff($last);
        $this->assertNull($this->row($this->driver, 'FIRST_100'));

        $this->postJson("/api/v1/driver/trips/{$last->trip_id}/complete")->assertOk();
        $this->assertSame('PAID', $this->row($this->driver, 'FIRST_100')->reward_status);
        $this->assertSame(50.0, (float) WalletTransaction::where('type', 'INCENTIVE')->sole()->amount);
        $this->getJson('/api/v1/driver/earnings')->assertJsonPath('totals.bonus', 50);
        $this->getJson('/api/v1/driver/incentives')->assertOk()->assertJsonPath('week_total', 50)
            ->assertJsonPath('recent.0.name', 'Badge: First 100')->assertJsonPath('recent.0.amount', 50)->assertJsonPath('recent.0.paid', true);
        $this->assertSame(50.0, RewardBudgetService::spent('BONUSES'));
        $this->assertSame(50.0, RewardBudgetService::spent('BONUSES', $this->terminal->toda->lgu_municipality));
        $this->assertSame(0.0, RewardBudgetService::spent('BONUSES', 'Elsewhere'));
    }

    public function test_the_reward_waits_when_the_budget_is_used_up(): void
    {
        $this->launch();
        Achievement::where('code', 'FIRST_100')->update(['target' => 1]);
        Achievement::where('code', 'ERRAND_HERO')->update(['target' => 1]);
        SystemConfiguration::where('key', 'BONUS_MONTHLY_BUDGET')->update(['value' => '50']);
        $b = $this->ride(droppedAt: now());
        Errand::create(['booking_id' => $b->id, 'kind' => 'PADALA', 'items' => 'Box', 'errand_fee' => 15]);
        $service = app(AchievementService::class);
        $service->check($this->driver);

        $this->assertSame('PAID', $this->row($this->driver, 'FIRST_100')->reward_status);
        $waiting = $this->row($this->driver, 'ERRAND_HERO');
        $this->assertSame('PENDING', $waiting->reward_status);
        $this->assertNotNull($waiting->earned_at);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->driver->id, 'body' => 'You earned the “Errand Hero” badge. Your ₱50 wallet credit comes next month.']);
        $this->assertSame(0, $service->runDaily()['paid']);

        $this->travelTo(Carbon::parse('2027-01-01 09:00', 'Asia/Manila'));
        $this->assertSame(1, $service->runDaily()['paid']);
        $this->assertSame(0, $service->runDaily()['paid']);
        $this->assertSame(100.0, (float) DriverWallet::where('driver_id', $this->driver->id)->value('balance'));
    }

    public function test_five_star_and_clean_record(): void
    {
        $this->launch();
        Achievement::where('code', 'FIVE_STAR_DRIVER')->update(['target' => 3]);
        Achievement::where('code', 'CLEAN_RECORD')->update(['target' => 2]);
        $service = app(AchievementService::class);
        foreach ([1, 5, 5] as $stars) {
            $this->travel(1)->minutes();
            RatingFeedback::create(['booking_id' => $this->ride(droppedAt: now())->id, 'passenger_id' => $this->passenger->id, 'driver_id' => $this->driver->id, 'rating' => $stars]);
        }
        $service->check($this->driver);
        $this->assertNull($this->row($this->driver, 'FIVE_STAR_DRIVER')->earned_at);
        // The next 5 stars pushes the 1-star out of the last three; rating a ride checks the driver.
        $this->travel(1)->minutes();
        $ride = $this->ride(droppedAt: now());
        $this->as($this->passenger)->postJson("/api/v1/passenger/bookings/{$ride->id}/rating", ['rating' => 5])->assertCreated();
        $this->assertNotNull($this->row($this->driver, 'FIVE_STAR_DRIVER')->earned_at);

        $admin = $this->user(UserRole::ADMIN);
        $act = fn (string $action, array $extra = []) => DriverConductAction::create($extra + ['driver_id' => $this->driver->id, 'action' => $action, 'category' => 'OTHER', 'reason' => 'x', 'issued_by' => $admin->id]);
        $months = function () use ($service) {
            $service->check($this->driver);

            return $this->row($this->driver, 'CLEAN_RECORD')->progress;
        };
        $this->assertSame(0, $months());
        $this->travelTo(Carbon::parse('2027-01-10 09:00', 'Asia/Manila'));
        $this->ride(droppedAt: now());
        $act('WARNING', ['lifted_at' => now()]);   // withdrawn, so it does not count
        $this->assertSame(1, $months());
        $suspension = $act('SUSPENSION', ['lifted_at' => now(), 'suspended_until' => now()]);   // served, still on record
        $this->assertSame(0, $months());
        $suspension->delete();
        // A month with no passengers breaks the run.
        $this->travelTo(Carbon::parse('2027-03-15 09:00', 'Asia/Manila'));
        $this->assertSame(0, $months());
        $this->ride(droppedAt: now());
        $this->ride(droppedAt: now()->subDays(40));
        $months();
        $this->assertNotNull($this->row($this->driver, 'CLEAN_RECORD')->earned_at);
    }

    public function test_admins_add_edit_and_switch_off_badges(): void
    {
        $this->launch();
        $this->ride(droppedAt: now());
        $this->ride(droppedAt: now());
        $finance = $this->user(UserRole::ADMIN);
        $this->actingAs($finance)->get('/admin/achievements')->assertOk()->assertSee('Road Veteran')->assertDontSee('Badges are off');
        $new = ['audience' => 'PASSENGER', 'name' => 'Two Rides', 'icon' => 'medal', 'criterion' => 'RIDES', 'target' => 2, 'reward_type' => 'POINTS', 'reward_amount' => 30];
        $this->post('/admin/achievements', ['reward_type' => 'WALLET'] + $new)->assertSessionHasErrors('reward_type');
        $this->post('/admin/achievements', ['criterion' => 'RATING'] + $new)->assertSessionHasErrors('criterion');
        $this->post('/admin/achievements', ['reward_type' => 'VOUCHER', 'reward_amount' => 500] + $new)->assertSessionHasErrors('reward_amount');
        $this->post('/admin/achievements', ['town' => 'Nowhere'] + $new)->assertSessionHasErrors('town');
        $this->post('/admin/achievements', $new)->assertSessionHasNoErrors();
        $badge = Achievement::where('name', 'Two Rides')->sole();
        $this->get('/admin/achievements?edit='.$badge->id)->assertOk()->assertSee('Edit “Two Rides”');

        // Already at the goal when the badge was added: the badge, no reward.
        $this->travel(1)->minutes();
        app(AchievementService::class)->runDaily();
        $row = UserAchievement::where('achievement_id', $badge->id)->sole();
        $this->assertSame([true, 'NONE'], [$row->from_past_rides, $row->reward_status]);

        // An easier goal does not pay everyone who already passed it.
        $suki = Achievement::where('code', 'SUKI')->sole();
        $this->put("/admin/achievements/{$suki->id}", ['name' => 'Suki', 'icon' => 'heart', 'criterion' => 'RIDES', 'target' => 2, 'reward_type' => 'POINTS', 'reward_amount' => 50])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        app(AchievementService::class)->check($this->passenger);
        $this->assertSame('NONE', $this->row($this->passenger, 'SUKI')->reward_status);

        $this->post("/admin/achievements/{$badge->id}/toggle")->assertSessionHas('status');
        $names = fn (User $u) => array_column($this->as($u)->getJson('/api/v1/me/achievements')->json('badges'), 'name');
        $this->assertContains('Two Rides', $names($this->passenger));                       // earned, so it stays
        $this->assertNotContains('Two Rides', $names($this->user(UserRole::PASSENGER)));
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'achievement_updated']);
        // The deploy seeder keeps what the admin changed.
        $this->seed(AchievementSeeder::class);
        $this->assertSame([2, 12], [$suki->fresh()->target, Achievement::count()]);
    }

    public function test_a_town_badge_and_filipino_text(): void
    {
        $this->launch();
        Achievement::where('code', 'SUKI')->update(['town' => 'Elsewhere']);
        $this->passenger->forceFill(['locale' => 'fil', 'lgu_municipality' => $this->terminal->toda->lgu_municipality])->save();

        $list = $this->as($this->passenger->fresh())->getJson('/api/v1/me/achievements')->assertJsonCount(5, 'badges')->json();
        $this->assertSame('Tapusin ang una mong sakay.', $this->badge($list, 'First Ride')['description']);
    }

    public function test_turning_badges_on_sets_the_launch_time_once(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $values = DB::table('system_configurations')->pluck('value', 'key')->all();
        $this->actingAs($admin)->put('/admin/config', ['values' => ['ACHIEVEMENTS_ENABLED' => '1'] + $values])->assertSessionHasNoErrors();
        $launched = AchievementService::launchedAt();
        $this->assertSame('2026-12-02 10:00', $launched?->timezone('Asia/Manila')->format('Y-m-d H:i'));

        $this->travel(3)->days();
        SystemConfiguration::where('key', 'ACHIEVEMENTS_ENABLED')->first()->update(['value' => '0']);
        SystemConfiguration::where('key', 'ACHIEVEMENTS_ENABLED')->first()->update(['value' => '1']);
        $this->assertTrue($launched->equalTo(AchievementService::launchedAt()));
    }
}
