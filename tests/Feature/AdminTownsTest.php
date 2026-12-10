<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\DiscountApplication;
use App\Models\DriverIncentive;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\FareOrdinance;
use App\Models\FraudFlag;
use App\Models\PassengerProfile;
use App\Models\SupportTicket;
use App\Models\SystemActivityLog;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\Town;
use App\Models\User;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Admins per town: an admin with towns assigned only sees and opens records in those towns. */
class AdminTownsTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = 'Sample Municipality';

    private Toda $homeToda;

    private Toda $bayToda;

    private Terminal $bayTerminal;

    private Town $bay;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);

        $this->homeToda = Toda::firstOrFail();
        $this->bayToda = $this->homeToda->replicate(['code']);
        $this->bayToda->fill(['code' => 'BAY-01', 'name' => 'Bay Lakeside TODA', 'lgu_municipality' => 'Bay'])->save();
        $this->bay = Town::where('name', 'Bay')->sole();
        $this->bayTerminal = Terminal::firstOrFail()->replicate();
        $this->bayTerminal->fill(['toda_id' => $this->bayToda->id, 'name' => 'Bay Pier Terminal'])->save();
    }

    private function bayAdmin(): User
    {
        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $admin->assignedTowns()->attach($this->bay->id, ['created_at' => now()]);

        return $admin;
    }

    private function driverIn(Toda $toda, string $phone, string $name): DriverProfile
    {
        $d = User::create(['full_name' => $name, 'phone_number' => $phone, 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $toda->id, 'body_number' => substr($phone, -3), 'is_active' => true]);

        return DriverProfile::create(['user_id' => $d->id, 'license_number' => 'L'.substr($phone, -4), 'verification_status' => 'ENDORSED_BY_TODA']);
    }

    public function test_a_super_admin_assigns_towns_to_an_admin(): void
    {
        $super = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $admin = User::factory()->role(UserRole::ADMIN)->create();

        $this->actingAs($super)->get("/admin/users/{$admin->id}/edit")->assertOk()->assertSee('Towns this admin looks after')->assertSee('Bay');
        $this->put("/admin/users/{$admin->id}", [
            'full_name' => $admin->full_name, 'phone_number' => $admin->phone_number, 'role' => 'ADMIN', 'is_active' => '1',
            'admin_towns' => [$this->bay->id],
        ])->assertRedirect('/admin/users');

        $this->assertSame(['Bay'], $admin->fresh()->assignedTowns->pluck('name')->all());
        $this->assertTrue(SystemActivityLog::where('action', 'admin_towns_changed')->exists());
        $this->get('/admin/users')->assertOk()->assertSee('Bay');

        // Unticking every town gives the admin every town again.
        $this->put("/admin/users/{$admin->id}", [
            'full_name' => $admin->full_name, 'phone_number' => $admin->phone_number, 'role' => 'ADMIN', 'is_active' => '1',
        ])->assertRedirect('/admin/users');
        $this->assertSame(0, $admin->fresh()->assignedTowns()->count());
    }

    public function test_an_admin_with_towns_only_sees_those_towns(): void
    {
        $this->driverIn($this->homeToda, '+639007000001', 'Home Driver');
        $this->driverIn($this->bayToda, '+639007000002', 'Bay Driver');
        $this->actingAs($this->bayAdmin());

        $this->get('/admin/towns')->assertOk()->assertSee('Bay')->assertDontSee(self::HOME)->assertDontSee('Add town')->assertDontSee('Copy setup');
        $this->get('/admin/towns/create')->assertForbidden();
        $this->get('/admin/towns/compare')->assertOk()->assertDontSee(self::HOME);

        $this->get('/admin/todas')->assertOk()->assertSee('Bay Lakeside TODA')->assertDontSee('Sample Poblacion TODA');
        $this->get('/admin/terminals')->assertOk()->assertSee('Bay Pier Terminal')->assertDontSee('Poblacion Public Market Terminal');
        $this->get('/admin/drivers')->assertOk()->assertSee('Bay Driver')->assertDontSee('Home Driver');
        $this->get('/admin/ordinances?town='.urlencode(self::HOME))->assertOk()->assertViewHas('town', 'Bay');
        $this->get('/admin/rides')->assertOk()->assertSee('Bay Lakeside TODA')->assertDontSee('Sample Poblacion TODA');
        $this->get('/admin/sos')->assertOk();
        $this->get('/admin/sos/feed')->assertOk();
        $this->get('/admin/toda-applications')->assertOk();
        $this->get('/admin/restrictions')->assertOk();
        $this->get('/town?town='.urlencode(self::HOME))->assertOk()->assertViewHas('currentTown', 'Bay');
    }

    public function test_an_admin_with_towns_cannot_open_or_change_records_elsewhere(): void
    {
        $home = Town::where('name', self::HOME)->sole();
        $homeDriver = $this->driverIn($this->homeToda, '+639007000003', 'Home Driver');
        $this->actingAs($this->bayAdmin());

        $this->get("/admin/todas/{$this->homeToda->id}/edit")->assertForbidden();
        $this->get("/admin/todas/{$this->bayToda->id}/edit")->assertOk();
        $this->get("/admin/terminals/{$this->bayTerminal->id}/edit")->assertOk();
        $this->get('/admin/terminals/'.Terminal::where('toda_id', $this->homeToda->id)->value('id').'/edit')->assertForbidden();
        $this->get("/admin/towns/{$home->id}/edit")->assertForbidden();
        $this->get("/admin/towns/{$this->bay->id}/edit")->assertOk();
        $this->get("/admin/drivers/{$homeDriver->id}")->assertForbidden();

        $this->post('/admin/ordinances', [
            'lgu_municipality' => self::HOME, 'ordinance_number' => '2026-1', 'trip_type' => 'IRIDE', 'base_fare' => 20,
            'base_distance_meters' => 1000, 'per_km_rate' => 5, 'night_differential_fee' => 0, 'max_peak_multiplier' => 1.2, 'effective_from' => '2026-12-01',
        ])->assertSessionHasErrors('lgu_municipality');
        $this->assertSame(0, FareOrdinance::where('lgu_municipality', self::HOME)->count());

        $this->post('/admin/terminals', [
            'toda_id' => $this->homeToda->id, 'name' => 'Sneaky', 'latitude' => 14.1, 'longitude' => 121.3, 'geofence_radius_meters' => 50,
        ])->assertSessionHasErrors('toda_id');
    }

    public function test_reports_queues_and_inbox_are_limited_to_the_admins_towns(): void
    {
        $asker = User::create(['full_name' => 'Ana Reyes', 'phone_number' => '+639007000010', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        $homeTicket = SupportTicket::create(['user_id' => $asker->id, 'toda_id' => $this->homeToda->id, 'category' => 'ACCOUNT', 'message' => 'Home town question here']);
        SupportTicket::create(['user_id' => $asker->id, 'toda_id' => $this->bayToda->id, 'category' => 'ACCOUNT', 'message' => 'Bay town question here']);
        SupportTicket::create(['user_id' => $asker->id, 'category' => 'ACCOUNT', 'message' => 'General question here']);
        $this->actingAs($this->bayAdmin());

        $this->get('/dashboard')->assertOk();
        $this->get('/dashboard/queue')->assertOk();
        foreach (['/admin/earnings', '/admin/reports/service', '/admin/ratings', '/admin/reports/monthly', '/admin/live-map', '/admin/fare-changes'] as $page) {
            $this->get($page)->assertOk()->assertSee('Bay Lakeside TODA')->assertDontSee('Sample Poblacion TODA');
        }
        // Asking for another town's TODA falls back to the admin's own towns.
        $this->get('/admin/earnings?toda='.$this->homeToda->id)->assertOk()->assertViewHas('filters', fn ($f) => $f['toda'] === null && $f['todas'] === [$this->bayToda->id]);
        $this->get('/admin/live-map/feed?toda='.$this->homeToda->id)->assertOk()->assertJsonMissing(['name' => 'Poblacion Public Market Terminal']);
        foreach (['/admin/renewals', '/admin/adjustments', '/admin/lost-items'] as $page) {
            $this->get($page)->assertOk();
        }

        $this->get('/admin/support')->assertOk()->assertSee('Bay town question')->assertSee('General question')->assertDontSee('Home town question');
        $this->get("/admin/support/{$homeTicket->id}")->assertForbidden();
    }

    public function test_admins_without_towns_and_super_admins_still_see_every_town(): void
    {
        foreach ([User::factory()->role(UserRole::ADMIN)->create(), User::factory()->role(UserRole::SUPER_ADMIN)->create()] as $user) {
            $this->actingAs($user)->get('/admin/todas')->assertOk()->assertSee('Bay Lakeside TODA')->assertSee('Sample Poblacion TODA');
            $this->get('/admin/towns')->assertOk()->assertSee('Add town');
            $this->get("/admin/todas/{$this->homeToda->id}/edit")->assertOk();
        }
    }

    /** A passenger who has ridden with this TODA (or no one, when $toda is null). */
    private function riderOf(?Toda $toda, string $phone, string $name): User
    {
        $p = User::create(['full_name' => $name, 'phone_number' => $phone, 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $p->id]);
        if ($toda) {
            $at = Terminal::where('toda_id', $toda->id)->firstOrFail()->location;
            Booking::create(['passenger_id' => $p->id, 'toda_id' => $toda->id, 'trip_type' => 'IRIDE', 'pickup_location' => $at, 'dropoff_location' => $at,
                'boarding_pin' => '0000', 'share_token' => Str::random(40), 'status' => 'COMPLETED']);
        }

        return $p;
    }

    public function test_passengers_discounts_fraud_flags_and_bonuses_follow_the_admins_towns(): void
    {
        $home = $this->riderOf($this->homeToda, '+639007000001', 'Hana Home');
        $bay = $this->riderOf($this->bayToda, '+639007000002', 'Bea Bay');
        $new = $this->riderOf(null, '+639007000003', 'Nina New');
        foreach ([$home, $new] as $p) {
            DiscountApplication::create(['user_id' => $p->id, 'discount_type' => 'SENIOR', 'id_number_last4' => '1234', 'file_path' => 'x.jpg']);
        }
        $flag = FraudFlag::create(['type' => 'FAKE_GPS', 'signal_key' => 'k1', 'user_id' => $home->id, 'count' => 1, 'evidence' => ['mock_gps' => 2, 'impossible_jumps' => 0, 'days' => 7, 'last_at' => now()->toIso8601String()], 'last_seen_at' => now()]);
        FraudFlag::create(['type' => 'FAKE_GPS', 'signal_key' => 'k2', 'user_id' => $bay->id, 'count' => 1, 'evidence' => ['mock_gps' => 2, 'impossible_jumps' => 0, 'days' => 7, 'last_at' => now()->toIso8601String()], 'last_seen_at' => now()]);
        $homeBonus = DriverIncentive::create(['kind' => 'BOOST', 'name' => 'Home boost', 'amount' => 5, 'toda_id' => $this->homeToda->id, 'funded_by' => 'IPASADA', 'starts_at' => now()]);
        $bayBonus = DriverIncentive::create(['kind' => 'BOOST', 'name' => 'Bay boost', 'amount' => 5, 'toda_id' => $this->bayToda->id, 'funded_by' => 'IPASADA', 'starts_at' => now()]);
        $allBonus = DriverIncentive::create(['kind' => 'BOOST', 'name' => 'Everyone boost', 'amount' => 5, 'toda_id' => null, 'funded_by' => 'IPASADA', 'starts_at' => now()]);

        $this->actingAs($this->bayAdmin());

        // Passengers: those who ride in Bay, and those with no town yet.
        $this->get('/admin/passengers')->assertOk()->assertSee('Bea Bay')->assertSee('Nina New')->assertDontSee('Hana Home');
        $this->get("/admin/passengers/{$bay->id}")->assertOk();
        $this->get("/admin/passengers/{$home->id}")->assertForbidden();

        // Discount checks and fraud flags follow the person's town.
        $this->get('/admin/discounts')->assertOk()->assertSee('Nina New')->assertDontSee('Hana Home');
        $this->get('/admin/discounts/'.DiscountApplication::where('user_id', $home->id)->value('id'))->assertForbidden();
        $this->get('/admin/discounts/'.DiscountApplication::where('user_id', $new->id)->value('id'))->assertOk();
        $this->get('/admin/fraud')->assertOk()->assertSee('Bea Bay')->assertDontSee('Hana Home');
        $this->post("/admin/fraud/{$flag->id}/review", ['decision' => 'DISMISSED', 'note' => 'Not mine to judge'])->assertForbidden();

        // Bonuses: Bay's and the every-TODA one show; only Bay's can be changed; new ones need a Bay TODA.
        $this->get('/admin/incentives')->assertOk()->assertSee('Bay boost')->assertSee('Everyone boost')->assertDontSee('Home boost');
        $this->post("/admin/incentives/{$allBonus->id}/toggle")->assertForbidden();
        $this->post("/admin/incentives/{$homeBonus->id}/toggle")->assertForbidden();
        $this->post("/admin/incentives/{$bayBonus->id}/toggle")->assertRedirect();
        $this->assertFalse($bayBonus->fresh()->is_active);
        $this->post('/admin/incentives', ['kind' => 'BOOST', 'name' => 'For all', 'amount' => 5, 'run_for_hours' => 2])->assertSessionHasErrors('toda_id');
        $this->post('/admin/incentives', ['kind' => 'BOOST', 'name' => 'For home', 'amount' => 5, 'run_for_hours' => 2, 'toda_id' => $this->homeToda->id])->assertSessionHasErrors('toda_id');
        $this->post('/admin/incentives', ['kind' => 'BOOST', 'name' => 'For bay', 'amount' => 5, 'run_for_hours' => 2, 'toda_id' => $this->bayToda->id])->assertSessionHasNoErrors();

        // An admin covering every town still sees everyone.
        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create());
        $this->get('/admin/passengers')->assertOk()->assertSee('Hana Home')->assertSee('Bea Bay');
        $this->get('/admin/incentives')->assertOk()->assertSee('Home boost');
    }
}
