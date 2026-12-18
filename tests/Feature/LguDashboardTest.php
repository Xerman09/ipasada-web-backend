<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\FareChangeRequest;
use App\Models\FareOrdinance;
use App\Models\FareRule;
use App\Models\PassengerProfile;
use App\Models\RoadRestriction;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/** Phase 25: the town's read-only view, the fare ordinance as a ceiling, and roads closed to tricycles. */
class LguDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Toda $toda;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-03 14:00:00', 'Asia/Manila'));
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->toda = Toda::firstOrFail();
    }

    private function box(float $lat, float $lng, float $d): Polygon
    {
        $ring = [[$lat - $d, $lng - $d], [$lat - $d, $lng + $d], [$lat + $d, $lng + $d], [$lat + $d, $lng - $d], [$lat - $d, $lng - $d]];

        return new Polygon([new LineString(array_map(fn ($p) => new Point($p[0], $p[1], 4326), $ring), 4326)], 4326);
    }

    private function member(Toda $toda, string $plate, string $mtopExpires): User
    {
        $n = ++$this->n;
        $d = User::factory()->role(UserRole::DRIVER)->create(['full_name' => "Driver {$plate}"]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'L'.$n, 'license_expiration_date' => now()->addYears(2), 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $toda->id, 'body_number' => (string) (100 + $n), 'is_active' => true, 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => $plate, 'mtop_number' => 'MTOP-'.$plate, 'mtop_expiration_date' => $mtopExpires,
            'chassis_number' => 'C'.$n, 'engine_number' => 'E'.$n, 'is_active' => true]);

        return $d;
    }

    private function lgu(?string $town = 'Sample Municipality'): User
    {
        return User::factory()->role(UserRole::LGU)->create(['lgu_municipality' => $town]);
    }

    public function test_an_lgu_account_reads_every_toda_in_its_town_and_nothing_else(): void
    {
        $other = Toda::create(['name' => 'Far Town TODA', 'code' => 'FAR-01', 'lgu_municipality' => 'Far Town', 'boundary_polygon' => $this->box(15.0, 121.0, 0.01)]);
        $this->member($this->toda, 'EXP-001', now()->subDays(3)->toDateString());
        $this->member($this->toda, 'SOON-02', now()->addDays(10)->toDateString());
        $this->member($this->toda, 'OK-0003', now()->addYear()->toDateString());
        $this->member($other, 'FAR-999', now()->subDay()->toDateString());
        $lgu = $this->lgu();

        $this->actingAs($lgu)->get('/dashboard')->assertRedirect(route('lgu.overview'));
        $this->get('/town')->assertOk()->assertSee('Sample Municipality overview')->assertSee($this->toda->code)->assertDontSee('FAR-01')
            ->assertSee('No fare ordinance is recorded');

        $this->get('/town/registry')->assertOk()->assertSee('EXP-001')->assertSee('SOON-02')->assertSee('OK-0003')->assertDontSee('FAR-999');
        $this->get('/town/registry?status=EXPIRED')->assertOk()->assertSee('EXP-001')->assertDontSee('SOON-02')->assertDontSee('OK-0003');
        $this->get('/town/registry?status=EXPIRING')->assertOk()->assertSee('SOON-02')->assertDontSee('EXP-001');
        $csv = $this->get('/town/registry.csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('EXP-001', $csv);
        $this->assertStringContainsString('Expired', $csv);
        $this->assertStringNotContainsString('FAR-999', $csv);
        // An admin can't widen an LGU account's town from the URL.
        $this->get('/town/registry?town=Far+Town')->assertOk()->assertDontSee('FAR-999');

        $this->get('/town/fares')->assertOk()->assertSee($this->toda->code);
        $this->get('/town/safety')->assertOk()->assertSee('SOS alerts');
        $this->get('/town/restrictions')->assertOk()->assertSee('No road restrictions yet');
        $this->get('/town/reports/monthly?month=2026-11')->assertOk()->assertSee('Report to the Sangguniang Bayan')->assertSee('November 2026')->assertSee($this->toda->code);
        $this->assertStringContainsString($this->toda->code, $this->get('/town/reports/monthly.csv?month=2026-11')->assertOk()->streamedContent());

        // Read-only, and no other part of the portal.
        $this->get('/admin/rides')->assertForbidden();
        $this->get('/toda/queue')->assertForbidden();
        $this->get('/dashboard/queue')->assertForbidden();
        $this->post('/admin/ordinances', [])->assertForbidden();

        // An LGU account without a town sees nothing.
        $this->actingAs($this->lgu(null))->get('/town')->assertForbidden();
        // Drivers and TODA presidents can't open the town view.
        $this->actingAs(User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $this->toda->id]))->get('/town')->assertForbidden();

        // An admin picks the town.
        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $this->actingAs($admin)->get('/town/registry?town=Far+Town')->assertOk()->assertSee('FAR-999')->assertDontSee('EXP-001');
        $this->get('/town/registry')->assertOk()->assertSee('FAR-999'); // remembered for the session
    }

    public function test_the_fare_ordinance_caps_toda_fare_requests_and_flags_fares_above_it(): void
    {
        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $president = User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $this->toda->id]);
        $fares = fn (array $iride) => ['fares' => [
            'IRIDE' => [...['base_fare' => 15, 'base_distance_meters' => 1000, 'per_km_rate' => 5, 'night_differential_fee' => 5, 'is_active' => 1], ...$iride],
            'WERIDE' => ['base_fare' => 12, 'base_distance_meters' => 1000, 'per_km_rate' => 3, 'night_differential_fee' => 3, 'is_active' => 1],
        ]];

        // A request sent before the ordinance, to be approved after it.
        $this->actingAs($president)->put('/toda/fares', $fares(['base_fare' => 18]))->assertSessionHas('status');
        $early = FareChangeRequest::where('status', 'PENDING')->sole();

        // The seeded iRide fare is ₱15 flag-down; the ordinance says ₱14.
        $this->actingAs($admin)->post('/admin/ordinances', [
            'lgu_municipality' => 'Sample Municipality', 'ordinance_number' => '2026-014', 'trip_type' => 'IRIDE', 'base_fare' => 14,
            'base_distance_meters' => 1000, 'per_km_rate' => 5, 'night_differential_fee' => 5, 'max_peak_multiplier' => 1, 'effective_from' => '2026-12-01',
        ])->assertRedirect()->assertSessionHas('status');
        // A future ordinance doesn't count yet.
        FareOrdinance::create(['lgu_municipality' => 'Sample Municipality', 'ordinance_number' => 'FUTURE', 'trip_type' => 'IRIDE', 'base_fare' => 10,
            'base_distance_meters' => 1000, 'per_km_rate' => 2, 'night_differential_fee' => 0, 'max_peak_multiplier' => 1, 'effective_from' => '2027-06-01']);

        $this->get('/admin/ordinances')->assertOk()->assertSee('2026-014')->assertSee('In effect')->assertSee('Upcoming');
        $this->post("/admin/fare-changes/{$early->id}/approve")->assertSessionHasErrors('fare');
        $this->assertSame('PENDING', $early->fresh()->status);
        $this->assertEquals(15, (float) FareRule::where('toda_id', $this->toda->id)->where('trip_type', 'IRIDE')->value('base_fare'));

        // The town sees the TODA above the ordinance.
        $lgu = $this->lgu();
        $this->actingAs($lgu)->get('/town/fares')->assertOk()->assertSee('Ord. 2026-014')->assertSee('Above:')->assertSee('flag-down ₱15.00 is above the ordinance');
        $this->get('/town')->assertSee('charge above the fare ordinance');

        // The TODA sees the ceiling, and a request above it is refused.
        $this->actingAs($president)->get('/toda/fares')->assertOk()->assertSee('Sample Municipality fare ordinance');
        $this->put('/toda/fares', $fares(['base_fare' => 16]))->assertSessionHasErrors('fare');
        $this->put('/toda/fares', $fares(['base_fare' => 14, 'base_distance_meters' => 800]))->assertSessionHasErrors('fare');
        $this->assertSame(1, FareChangeRequest::count(), 'nothing new was sent');
        $this->put('/toda/fares', $fares(['base_fare' => 14]))->assertSessionHas('status');
        $this->assertSame(2, FareChangeRequest::count());
        // No peak pricing under this ordinance.
        $this->post('/toda/fares/peak-hours', ['day_of_week' => 1, 'start_time' => '07:00', 'end_time' => '09:00', 'multiplier' => 1.2])->assertSessionHasErrors('fare');

        $this->actingAs($admin)->post('/admin/fare-changes/'.FareChangeRequest::where('status', 'PENDING')->sole()->id.'/approve')->assertSessionHas('status');
        $this->actingAs($lgu)->get('/town/fares')->assertDontSee('Above:');
    }

    /**
     * Phase 36.2 decision (2026-12-18): a fare request above the ordinance is refused, never cut
     * down to the ceiling on its own. The TODA is told every part that goes over and fixes it.
     */
    public function test_fares_above_the_ordinance_are_refused_not_cut_down(): void
    {
        $president = User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $this->toda->id]);
        $ordinance = ['ordinance_number' => '2026-020', 'base_distance_meters' => 1000, 'effective_from' => '2026-12-01'];
        FareOrdinance::create([...$ordinance, 'lgu_municipality' => 'Sample Municipality', 'trip_type' => 'IRIDE', 'base_fare' => 15, 'per_km_rate' => 5, 'night_differential_fee' => 5, 'max_peak_multiplier' => 1.5]);
        // A cheaper town's ordinance does not apply to this TODA.
        FareOrdinance::create([...$ordinance, 'lgu_municipality' => 'Far Town', 'trip_type' => 'IRIDE', 'base_fare' => 8, 'per_km_rate' => 2, 'night_differential_fee' => 0, 'max_peak_multiplier' => 1]);
        $before = FareRule::where('toda_id', $this->toda->id)->orderBy('trip_type')->get(['trip_type', 'base_fare', 'per_km_rate', 'night_differential_fee'])->toArray();
        $fares = fn (array $iride, array $weride = []) => ['fares' => [
            'IRIDE' => [...['base_fare' => 15, 'base_distance_meters' => 1000, 'per_km_rate' => 5, 'night_differential_fee' => 5, 'is_active' => 1], ...$iride],
            'WERIDE' => [...['base_fare' => 12, 'base_distance_meters' => 1000, 'per_km_rate' => 3, 'night_differential_fee' => 3, 'is_active' => 1], ...$weride],
        ]];

        // Two parts over: refused, both named, nothing saved or lowered.
        $this->actingAs($president)->put('/toda/fares', $fares(['per_km_rate' => 6, 'night_differential_fee' => 7]))->assertSessionHasErrors('fare');
        $error = session('errors')->first('fare');
        $this->assertStringContainsString('per km ₱6.00 is above the ordinance\'s ₱5.00', $error);
        $this->assertStringContainsString('night fee ₱7.00 is above the ordinance\'s ₱5.00', $error);
        $this->assertSame(0, FareChangeRequest::count());
        $this->assertSame($before, FareRule::where('toda_id', $this->toda->id)->orderBy('trip_type')->get(['trip_type', 'base_fare', 'per_km_rate', 'night_differential_fee'])->toArray());

        // Exactly at the ceiling is fine; weRide has no ordinance, so it is not limited.
        $this->put('/toda/fares', $fares(['base_fare' => 15, 'per_km_rate' => 5], ['base_fare' => 20]))->assertSessionHas('status');
        $sent = FareChangeRequest::sole();
        $this->assertEquals(20, $sent->proposed['WERIDE']['base_fare'], 'sent as asked, not changed');

        // Peak pricing up to the cap only.
        $this->post('/toda/fares/peak-hours', ['day_of_week' => 1, 'start_time' => '07:00', 'end_time' => '09:00', 'multiplier' => 1.5])->assertSessionHas('status');
        $this->post('/toda/fares/peak-hours', ['day_of_week' => 2, 'start_time' => '07:00', 'end_time' => '09:00', 'multiplier' => 1.6])->assertSessionHasErrors('fare');
        $this->assertStringContainsString('up to 1.5x only', session('errors')->first('fare'));
    }

    public function test_pickups_and_drop_offs_on_a_restricted_road_are_refused_while_it_is_in_force(): void
    {
        $t = Terminal::firstOrFail()->location;
        $admin = User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'COMPLIANCE']);
        // A strip 0.004–0.006 degrees north of the terminal (inside the TODA area).
        $strip = [[$t->latitude + 0.004, $t->longitude - 0.01], [$t->latitude + 0.004, $t->longitude + 0.01], [$t->latitude + 0.006, $t->longitude + 0.01], [$t->latitude + 0.006, $t->longitude - 0.01]];
        $this->actingAs($admin)->get('/admin/restrictions/create')->assertOk();
        $this->post('/admin/restrictions', ['lgu_municipality' => 'Sample Municipality', 'name' => 'National Highway', 'reason' => 'no tricycles on the highway',
            'area' => json_encode([[1, 1], [2, 2]]), 'is_active' => 1])->assertSessionHasErrors('area');
        $this->post('/admin/restrictions', ['lgu_municipality' => 'Sample Municipality', 'name' => 'National Highway', 'reason' => 'no tricycles on the highway',
            'area' => json_encode($strip), 'is_active' => 1])->assertRedirect(route('admin.restrictions.index'));
        $restriction = RoadRestriction::sole();
        $this->get('/admin/restrictions')->assertOk()->assertSee('National Highway')->assertSee('In force');
        $this->get("/admin/restrictions/{$restriction->id}/edit")->assertOk();

        $passenger = User::factory()->role(UserRole::PASSENGER)->create();
        PassengerProfile::create(['user_id' => $passenger->id, 'kyc_tier' => 'TIER_2_VERIFIED']);
        $estimate = fn (float $north, float $dropNorth) => $this->actingAs($passenger, 'sanctum')->postJson('/api/v1/passenger/fare-estimate', [
            'pickup_latitude' => $t->latitude + $north, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + $dropNorth, 'dropoff_longitude' => $t->longitude,
            'booker_latitude' => $t->latitude + $north, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
        ]);

        $estimate(0.005, 0.02)->assertStatus(422)->assertJsonPath('reason', 'ROAD_RESTRICTED')
            ->assertJsonPath('message', 'Tricycles may not stop on National Highway (no tricycles on the highway). Move the pickup pin to a side street.');
        $estimate(0.0, 0.005)->assertStatus(422)->assertJsonPath('reason', 'ROAD_RESTRICTED');
        $estimate(0.0, 0.02)->assertOk(); // crossing the highway is fine; only stopping on it isn't

        $key = (string) Str::uuid();
        $this->actingAs($passenger, 'sanctum')->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', [
            'trip_type' => 'IRIDE', 'pickup_latitude' => $t->latitude + 0.005, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.02, 'dropoff_longitude' => $t->longitude, 'payment_method' => 'CASH',
            'booker_latitude' => $t->latitude + 0.005, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
        ])->assertStatus(422)->assertJsonPath('reason', 'ROAD_RESTRICTED');
        Redis::del('idempotency:booking:'.$passenger->id.':'.hash('sha256', $key));

        // The town sees it on its map.
        $this->actingAs($this->lgu())->get('/town/restrictions')->assertOk()->assertSee('National Highway')->assertSee('In force');

        // A closure that has ended no longer blocks anything.
        $restriction->update(['starts_at' => now()->subDays(3), 'ends_at' => now()->subDay()]);
        $estimate(0.005, 0.02)->assertOk();
        // Nor does one switched off.
        $restriction->update(['ends_at' => null, 'is_active' => false]);
        $estimate(0.005, 0.02)->assertOk();
    }

    public function test_only_a_super_admin_creates_lgu_accounts_tied_to_a_town(): void
    {
        $body = ['full_name' => 'Engr. Ramon Villanueva', 'phone_number' => '+639171234500', 'role' => 'LGU', 'password' => 'secret12345', 'password_confirmation' => 'secret12345'];

        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create())->post('/admin/users', $body + ['lgu_municipality' => 'Sample Municipality'])->assertSessionHasErrors('role');

        $super = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->actingAs($super)->post('/admin/users', $body)->assertSessionHasErrors('lgu_municipality');
        $this->post('/admin/users', $body + ['lgu_municipality' => 'Nowhere'])->assertSessionHasErrors('lgu_municipality');
        $this->post('/admin/users', $body + ['lgu_municipality' => 'Sample Municipality'])->assertRedirect(route('admin.users.index'));
        $lgu = User::where('phone_number', '+639171234500')->sole();
        $this->assertSame(UserRole::LGU, $lgu->role);
        $this->assertSame('Sample Municipality', $lgu->lgu_municipality);
        $this->get("/admin/users/{$lgu->id}/edit")->assertOk()->assertSee('Town (LGU accounts only)');
    }
}
