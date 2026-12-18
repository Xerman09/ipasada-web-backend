<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Models\Booking;
use App\Models\DriverIncentive;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\IncentiveAward;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleCareItem;
use App\Models\WalletTransaction;
use App\Services\IncentiveService;
use App\Services\PushNotificationService;
use App\Services\RewardBudgetService;
use App\Services\VehicleCareService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Phase 22: goals, streaks and boosts; the yearly earnings summary; tricycle care. */
class DriverIncentivesTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TripStatusChanged::class, TerminalQueueUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->travelTo(Carbon::parse('2026-12-02 10:00', 'Asia/Manila'));
        $this->terminal = Terminal::firstOrFail();
        $this->driver = $this->makeDriver();
    }

    private function makeDriver(): User
    {
        $d = User::create(['full_name' => 'Ramon '.++$this->n.' Reyes', 'phone_number' => '+6390030000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'R'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => '7'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (800 + $this->n).'-BNS', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n, 'is_active' => true]);

        return $d;
    }

    /** A trip in progress with $n passengers on board, or already dropped off at $droppedAt. */
    private function passengers(int $n, ?Carbon $droppedAt = null, ?User $driver = null): array
    {
        $driver ??= $this->driver;
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $driver->id,
            'vehicle_id' => $driver->vehicles()->value('id'), 'trip_type' => 'IRIDE', 'status' => $droppedAt ? 'COMPLETED' : 'IN_PROGRESS']);
        $p = $this->terminal->location;

        return collect(range(1, $n))->map(function () use ($trip, $p, $droppedAt) {
            $pax = User::create(['full_name' => 'Pax '.++$this->n, 'phone_number' => '+6390030000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);

            return Booking::create(['trip_id' => $trip->id, 'passenger_id' => $pax->id, 'trip_type' => 'IRIDE',
                'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.02, $p->longitude, 4326),
                'calculated_fare' => 30, 'boarding_pin' => '1234', 'share_token' => Str::random(64),
                'status' => $droppedAt ? 'COMPLETED' : 'BOARDED', 'dropped_off_at' => $droppedAt]);
        })->all();
    }

    private function asDriver(?User $driver = null): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($driver ?? $this->driver, 'sanctum');
    }

    private function admin(): User
    {
        return User::create(['full_name' => 'Ana Admin', 'phone_number' => '+639003999999', 'password' => 'unused-password', 'role' => UserRole::ADMIN]);
    }

    public function test_ipasada_goals_and_boosts_are_paid_into_the_wallet(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get('/admin/incentives')->assertOk()->assertSee('No bonuses yet');
        $this->post('/admin/incentives', ['kind' => 'GOAL', 'name' => 'Two today', 'amount' => 50, 'period' => 'DAY', 'target_rides' => 2])->assertSessionHasNoErrors();
        $this->post('/admin/incentives', ['kind' => 'BOOST', 'name' => 'Rainy morning', 'amount' => 5, 'run_for_hours' => 2])->assertSessionHasNoErrors();
        $this->post('/admin/incentives', ['kind' => 'BOOST', 'name' => 'Evening rush', 'amount' => 3, 'boost_from' => '17:00', 'boost_to' => '19:00'])->assertSessionHasNoErrors();
        // Limits: a boost is at most ₱50 per passenger; a goal needs a number of passengers.
        $this->post('/admin/incentives', ['kind' => 'BOOST', 'name' => 'Too much', 'amount' => 60])->assertSessionHasErrors('amount');
        $this->post('/admin/incentives', ['kind' => 'GOAL', 'name' => 'No target', 'amount' => 10, 'period' => 'DAY'])->assertSessionHasErrors('target_rides');
        $this->assertSame(3, DriverIncentive::count());

        [$a, $b] = $this->passengers(2);
        $this->asDriver()->postJson("/api/v1/driver/bookings/{$a->id}/dropoff")->assertOk()->assertJsonPath('bonus', 5);   // the rainy boost; not the evening one
        $this->getJson('/api/v1/driver/incentives')->assertOk()
            ->assertJsonPath('goals.0.name', 'Two today')->assertJsonPath('goals.0.done', 1)->assertJsonPath('goals.0.remaining', 1)->assertJsonPath('goals.0.earned', false)
            ->assertJsonPath('boosts.0.on_now', true)->assertJsonPath('boosts.1.on_now', false);

        $this->postJson("/api/v1/driver/bookings/{$b->id}/dropoff")->assertOk()->assertJsonPath('bonus', 55);
        $this->getJson('/api/v1/driver/incentives')->assertJsonPath('goals.0.earned', true)->assertJsonPath('week_total', 60);
        $this->assertSame(60.0, (float) DriverWallet::where('driver_id', $this->driver->id)->value('balance'));
        $this->assertSame(3, WalletTransaction::where('type', 'INCENTIVE')->count());
        $this->getJson('/api/v1/driver/earnings')->assertJsonPath('totals.bonus', 60)->assertJsonPath('totals.kept', 120)->assertJsonPath('by_day.0.bonus', 60);

        // A third passenger the same day: the boost again, but the goal only once a day.
        [$c] = $this->passengers(1);
        $this->postJson("/api/v1/driver/bookings/{$c->id}/dropoff")->assertJsonPath('bonus', 5);
        // After the boost ends, nothing extra.
        $this->travel(3)->hours();
        [$d] = $this->passengers(1);
        $this->postJson("/api/v1/driver/bookings/{$d->id}/dropoff")->assertJsonPath('bonus', 0);

        // Switched off by an admin: no longer counted.
        $goal = DriverIncentive::where('name', 'Two today')->firstOrFail();
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->post("/admin/incentives/{$goal->id}/toggle")->assertSessionHas('status');
        $this->assertFalse($goal->fresh()->is_active);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'incentive_awarded']);
    }

    public function test_a_toda_streak_is_paid_in_cash_and_marked_paid(): void
    {
        $president = User::where('role', 'TODA_PRESIDENT')->firstOrFail();
        $this->actingAs($president)->post('/toda/incentives', ['kind' => 'STREAK', 'name' => 'Three-day streak', 'amount' => 100, 'target_rides' => 1, 'streak_days' => 3, 'starts_at' => '2026-11-25 00:00'])->assertSessionHasNoErrors();
        // A president cannot set bonuses for another TODA.
        $this->post('/toda/incentives', ['kind' => 'GOAL', 'name' => 'X', 'amount' => 10, 'period' => 'DAY', 'target_rides' => 1, 'toda_id' => $president->toda_id])->assertSessionHasErrors('toda_id');
        $streak = DriverIncentive::firstOrFail();
        $this->assertSame('TODA', $streak->funded_by);
        $this->assertSame($president->toda_id, $streak->toda_id);

        $this->passengers(1, now()->subDays(2));
        $this->passengers(1, now()->subDay());
        $this->asDriver()->getJson('/api/v1/driver/incentives')->assertJsonPath('goals.0.streak_run', 2)->assertJsonPath('goals.0.remaining', 1);
        [$today] = $this->passengers(1);
        $this->postJson("/api/v1/driver/bookings/{$today->id}/dropoff")->assertJsonPath('bonus', 100);

        $award = IncentiveAward::firstOrFail();
        $this->assertNull($award->paid_at);
        $this->assertSame(0, WalletTransaction::where('type', 'INCENTIVE')->count());   // the TODA pays cash
        $this->getJson('/api/v1/driver/incentives')->assertJsonPath('recent.0.paid', false)->assertJsonPath('recent.0.funded_by', 'TODA');

        // The next day starts a new streak.
        $this->travel(1)->days();
        [$next] = $this->passengers(1);
        $this->postJson("/api/v1/driver/bookings/{$next->id}/dropoff")->assertJsonPath('bonus', 0);

        $this->app['auth']->forgetGuards();
        $this->actingAs($president)->get('/toda/incentives')->assertOk()->assertSee('To pay in cash')->assertSee($this->driver->full_name);
        $this->post("/toda/incentives/awards/{$award->id}/paid")->assertSessionHas('status', 'Marked paid.');
        $this->assertNotNull($award->fresh()->paid_at);
        $this->post("/toda/incentives/awards/{$award->id}/paid")->assertStatus(409);
        // An admin cannot switch off a TODA's own bonus.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin())->post("/admin/incentives/{$streak->id}/toggle")->assertNotFound();
    }

    public function test_the_yearly_summary_downloads_with_a_signed_link(): void
    {
        $this->passengers(2, Carbon::parse('2026-03-10 09:00', 'Asia/Manila'));
        $this->passengers(1, Carbon::parse('2026-11-30 09:00', 'Asia/Manila'));

        $this->asDriver()->getJson('/api/v1/driver/earnings/year?year=2026')->assertOk()
            ->assertJsonPath('totals.passengers', 3)->assertJsonPath('totals.fares', 90)
            ->assertJsonPath('by_month.2.month', '2026-03')->assertJsonPath('by_month.2.passengers', 2)
            ->assertJsonCount(12, 'by_month');
        $this->getJson('/api/v1/driver/earnings/year?year=2031')->assertUnprocessable();

        $link = $this->postJson('/api/v1/driver/earnings/year/link', ['year' => 2026])->assertOk()->json();
        $this->app['auth']->forgetGuards();
        $this->get($link['url'])->assertOk()->assertSee($this->driver->full_name)->assertSee('₱90.00')->assertSee('not an official BIR form');
        $csv = $this->get($link['csv_url'])->assertOk()->streamedContent();
        $this->assertStringContainsString('March', $this->get($link['url'])->getContent());
        $this->assertStringContainsString('Total,3,90', $csv);
        // Changing the driver or year in the link breaks the signature.
        $this->get(str_replace('/2026', '/2025', $link['url']))->assertForbidden();
        $this->travel(31)->minutes();
        $this->get($link['url'])->assertForbidden();
    }

    public function test_tricycle_care_reminders_and_fuel_log(): void
    {
        $res = $this->asDriver()->getJson('/api/v1/driver/vehicle-care')->assertOk()->assertJsonCount(4, 'items')->assertJsonPath('items.0.kind', 'OIL_CHANGE')->assertJsonPath('items.0.state', 'UNSET');
        $oil = $res->json('items.0.id');

        $this->postJson("/api/v1/driver/vehicle-care/{$oil}/done", ['odometer_km' => 10000])->assertOk()
            ->assertJsonPath('item.state', 'OK')->assertJsonPath('item.due_on', '2027-01-31')->assertJsonPath('item.due_km', 11500);
        $this->postJson('/api/v1/driver/fuel-logs', ['filled_on' => '2026-12-01', 'liters' => 4, 'amount' => 260, 'odometer_km' => 11000])->assertCreated();
        $this->postJson('/api/v1/driver/fuel-logs', ['filled_on' => '2026-12-02', 'liters' => 5, 'amount' => 325, 'odometer_km' => 11420])->assertCreated()
            ->assertJsonPath('fuel.km_per_liter', 84)->assertJsonPath('fuel.month_spent', 585);
        $this->getJson('/api/v1/driver/vehicle-care')->assertJsonPath('items.0.km_left', 80)->assertJsonPath('items.0.state', 'SOON');
        $this->postJson('/api/v1/driver/fuel-logs', ['filled_on' => '2026-12-03', 'liters' => 5, 'amount' => 300])->assertUnprocessable();   // not in the future

        // Registration: a fixed date.
        $reg = VehicleCareItem::where('kind', 'REGISTRATION')->firstOrFail();
        $this->putJson("/api/v1/driver/vehicle-care/{$reg->id}", ['due_on' => '2026-12-04'])->assertOk()->assertJsonPath('item.days_left', 2)->assertJsonPath('item.state', 'SOON');
        $this->putJson("/api/v1/driver/vehicle-care/{$reg->id}", ['label' => 'Renamed'])->assertUnprocessable();
        $this->postJson('/api/v1/driver/vehicle-care', ['label' => 'Chain and sprocket', 'every_days' => 90])->assertCreated()->assertJsonPath('item.kind', 'OTHER');

        // Another driver cannot touch these.
        $other = $this->makeDriver();
        $this->asDriver($other)->postJson("/api/v1/driver/vehicle-care/{$oil}/done")->assertNotFound();

        // Daily reminders: oil (80 km left) and registration (2 days), once each.
        $push = $this->mock(PushNotificationService::class);
        $push->shouldReceive('send')->twice()->andReturnTrue();
        $this->assertSame(2, app(VehicleCareService::class)->sendReminders());
        $this->assertSame(0, app(VehicleCareService::class)->sendReminders());
    }

    /** Phase 38.4 */
    public function test_ipasada_bonuses_stop_when_the_monthly_budget_is_used_up(): void
    {
        config(['mail.default' => 'array', 'operations.alerts.email' => 'ops@example.test', 'operations.alerts.always' => true]);
        SystemConfiguration::updateOrCreate(['key' => 'BONUS_MONTHLY_BUDGET'], ['value' => '10']);
        $admin = $this->admin();
        $this->actingAs($admin)->post('/admin/incentives', ['kind' => 'BOOST', 'name' => 'Rainy morning', 'amount' => 5, 'run_for_hours' => 2])->assertSessionHasNoErrors();

        [$a, $b, $c] = $this->passengers(3);
        $this->asDriver()->postJson("/api/v1/driver/bookings/{$a->id}/dropoff")->assertOk()->assertJsonPath('bonus', 5);
        $this->assertDatabaseMissing('system_activity_logs', ['action' => 'reward_budget_80']);   // half used: no alert yet
        $this->postJson("/api/v1/driver/bookings/{$b->id}/dropoff")->assertOk()->assertJsonPath('bonus', 5);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'reward_budget_100']);
        $this->postJson("/api/v1/driver/bookings/{$c->id}/dropoff")->assertOk()->assertJsonPath('bonus', 0);
        $this->assertSame(10.0, RewardBudgetService::spent('BONUSES'));

        $this->app['auth']->forgetGuards();
        $this->withoutVite()->actingAs($admin)->get('/admin/incentives')->assertOk()->assertSee('Monthly budget for iPasada driver bonuses')->assertSee('Used up');
    }

    /** Phase 38.6 */
    public function test_rides_with_one_passenger_count_toward_a_goal_only_twice_a_day(): void
    {
        $this->actingAs($this->admin())->post('/admin/incentives', ['kind' => 'GOAL', 'name' => 'Four today', 'amount' => 40, 'period' => 'DAY', 'target_rides' => 4])->assertSessionHasNoErrors();
        [$a] = $this->passengers(1, now()->subHours(2));
        $friend = $a->passenger_id;
        // The same friend three more times: only the first two of the four rides count.
        foreach (range(1, 3) as $i) {
            [$again] = $this->passengers(1, now()->subHour());
            $again->update(['passenger_id' => $friend]);
        }
        $service = app(IncentiveService::class);
        $this->assertSame(IncentiveService::GOAL_RIDES_PER_PASSENGER, array_sum($service->passengersByDay($this->driver->id, now()->startOfDay(), now()->endOfDay())));

        // Walk-ins share one account, so each one counts.
        foreach (range(1, 2) as $i) {
            [$walkIn] = $this->passengers(1, now()->subMinutes(30));
            $walkIn->update(['passenger_id' => $friend, 'booking_channel' => 'WALK_IN']);
        }
        $this->assertSame(4, array_sum($service->passengersByDay($this->driver->id, now()->startOfDay(), now()->endOfDay())));
        $this->asDriver()->getJson('/api/v1/driver/incentives')->assertOk()->assertJsonPath('goals.0.done', 4);
    }
}
