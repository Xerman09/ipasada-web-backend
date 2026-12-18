<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\BookingDispatchUpdated;
use App\Events\DispatchOfferSent;
use App\Events\TerminalQueueUpdated;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\FareOrdinance;
use App\Models\PassengerProfile;
use App\Models\RoadRestriction;
use App\Models\SupportTicket;
use App\Models\SystemActivityLog;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Toda;
use App\Models\Town;
use App\Models\TownWaitlist;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\ComplaintService;
use App\Services\DispatchService;
use App\Services\ErrandService;
use App\Services\RewardService;
use App\Services\SettlementService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/** Phase 28: several towns on one system, each with its own status and settings. */
class TownsTest extends TestCase
{
    use RefreshDatabase;

    private const TOWN = 'Sample Municipality';

    private Terminal $terminal;

    private User $admin;

    /** @var list<string> */
    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-06 10:00:00', 'Asia/Manila'));
        Event::fake([DispatchOfferSent::class, TerminalQueueUpdated::class, BookingDispatchUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $this->admin = User::factory()->role(UserRole::ADMIN)->create();
    }

    protected function tearDown(): void
    {
        foreach ($this->redisKeys as $k) {
            Redis::del($k);
        }
        parent::tearDown();
    }

    private function waitingDriver(): User
    {
        $d = User::create(['full_name' => 'Driver Uno', 'phone_number' => '+639008000001', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'TW1', 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'TW-1', 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => '801-TWN', 'mtop_number' => 'M1', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C1', 'engine_number' => 'E1', 'is_active' => true]);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => 1, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);

        return $d;
    }

    private function passenger(): User
    {
        $p = User::create(['full_name' => 'Ana Reyes', 'phone_number' => '+639008000002', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $p->id, 'kyc_tier' => 'TIER_2_VERIFIED']);

        return $p;
    }

    private function trip(): array
    {
        $t = $this->terminal->location;

        return [
            'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.03, 'dropoff_longitude' => $t->longitude,
            'booker_latitude' => $t->latitude + 0.002, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
        ];
    }

    private function book(User $passenger): TestResponse
    {
        $key = (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$passenger->id.':'.hash('sha256', $key);
        $this->app['auth']->forgetGuards();

        return $this->actingAs($passenger, 'sanctum')->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/passenger/bookings', $this->trip() + ['trip_type' => 'IRIDE', 'payment_method' => 'CASH']);
    }

    public function test_towns_are_listed_and_a_toda_in_a_new_town_adds_it(): void
    {
        $this->assertSame([self::TOWN], Town::names()->all());
        $this->assertSame('ACTIVE', Town::where('name', self::TOWN)->value('status'));

        $toda = Toda::firstOrFail()->replicate(['code']);
        $toda->fill(['code' => 'BAY-01', 'name' => 'Bay TODA', 'lgu_municipality' => 'Bay'])->save();
        $this->assertTrue(Town::where('name', 'Bay')->where('status', 'ACTIVE')->exists());

        $this->actingAs($this->admin)->get('/admin/towns')->assertOk()->assertSee(self::TOWN)->assertSee('Bay')->assertSee('Copy setup');
        $this->get('/admin/todas/create')->assertOk()->assertSee('town-names', false);
    }

    public function test_a_new_town_can_start_from_another_towns_setup(): void
    {
        $source = Town::where('name', self::TOWN)->sole();
        $source->update(['settings' => ['DEFAULT_COMMISSION_RATE' => '0.12', 'ERRAND_FEE_PABILI' => '30']]);
        FareOrdinance::create([
            'lgu_municipality' => self::TOWN, 'ordinance_number' => '2026-014', 'trip_type' => 'IRIDE', 'base_fare' => 20,
            'base_distance_meters' => 1000, 'per_km_rate' => 5, 'night_differential_fee' => 5, 'max_peak_multiplier' => 1.2, 'effective_from' => '2026-01-01',
        ]);

        $this->actingAs($this->admin)->get("/admin/towns/create?from={$source->id}")->assertOk()->assertSee('Copy setup from');
        $this->post('/admin/towns', [
            'name' => 'Calauan', 'province' => 'Laguna', 'status' => 'SETUP', 'copy_from' => $source->id, 'copy_ads' => '1',
            'settings' => ['DEFAULT_COMMISSION_RATE' => '', 'ERRAND_FEE_PABILI' => '', 'ERRAND_FEE_PADALA' => ''],
        ])->assertRedirect('/admin/towns')->assertSessionHas('status', fn ($s) => str_contains($s, 'Copied from '.self::TOWN.': settings, 1 fare ordinance'));

        $town = Town::where('name', 'Calauan')->sole();
        $this->assertSame('SETUP', $town->status);
        $this->assertSame($source->id, $town->copied_from_id);
        $this->assertEqualsCanonicalizing(['DEFAULT_COMMISSION_RATE' => '0.12', 'ERRAND_FEE_PABILI' => '30'], $town->settings);
        $copy = FareOrdinance::where('lgu_municipality', 'Calauan')->sole();
        $this->assertSame('2026-12-06', $copy->effective_from->toDateString());
        $this->assertStringContainsString('Copied from '.self::TOWN, $copy->notes);
        $this->assertTrue(SystemActivityLog::where('action', 'town_created')->exists());

        // A town's own settings win over the system ones; blank means the system setting.
        $this->assertSame(0.12, SettlementService::commissionRate('Calauan'));
        $this->assertSame(30, ErrandService::setting('ERRAND_FEE_PABILI', 'Calauan'));
        $this->assertSame(15, ErrandService::setting('ERRAND_FEE_PADALA', 'Calauan'));
        $this->assertSame(0.10, SettlementService::commissionRate());

        $this->post('/admin/towns', ['name' => 'Calauan', 'status' => 'ACTIVE'])->assertSessionHasErrors('name');
        $this->post('/admin/towns', ['name' => 'Pila', 'status' => 'OPEN', 'settings' => ['DEFAULT_COMMISSION_RATE' => '0.9']])
            ->assertSessionHasErrors(['status', 'settings.DEFAULT_COMMISSION_RATE']);
    }

    public function test_passengers_cannot_book_in_a_town_being_set_up_or_paused(): void
    {
        $town = Town::where('name', self::TOWN)->sole();
        $town->update(['status' => 'SETUP', 'hotline_phone' => '0917 555 0100']);
        $this->waitingDriver();
        $passenger = $this->passenger();

        $this->actingAs($passenger, 'sanctum')->postJson('/api/v1/passenger/fare-estimate', $this->trip())
            ->assertStatus(422)->assertJsonPath('reason', 'TOWN_NOT_OPEN')->assertJsonPath('message', 'iPasada is not open in '.self::TOWN.' yet. We will let you know when it starts.')
            ->assertJsonPath('town', ['name' => self::TOWN, 'status' => 'SETUP', 'hotline_phone' => '0917 555 0100', 'waiting' => false]);
        $this->book($passenger)->assertStatus(422)->assertJsonPath('reason', 'TOWN_NOT_OPEN');
        $this->assertSame('WAITING', TerminalQueue::value('status'), 'the driver keeps their place');

        $town->update(['status' => 'PAUSED']);
        $this->book($passenger)->assertStatus(422)->assertJsonPath('message', 'iPasada is paused in '.self::TOWN.' for now. Please try again later.');

        $town->update(['status' => 'ACTIVE', 'settings' => ['ERRAND_FEE_PADALA' => '40']]);
        $this->actingAs($passenger, 'sanctum')->postJson('/api/v1/passenger/fare-estimate', $this->trip())->assertOk()
            ->assertJsonPath('errands.fees.PADALA', 40);
        $this->book($passenger)->assertCreated();
    }

    public function test_renaming_a_town_updates_everything_that_names_it(): void
    {
        $town = Town::where('name', self::TOWN)->sole();
        $lgu = User::factory()->role(UserRole::LGU)->create(['lgu_municipality' => self::TOWN]);

        $this->actingAs($this->admin)->get("/admin/towns/{$town->id}/edit")->assertOk()->assertSee('Renaming updates');
        $this->put("/admin/towns/{$town->id}", ['name' => 'San Pablo City', 'status' => 'ACTIVE', 'hotline_phone' => '0917 000 0000'])
            ->assertRedirect('/admin/towns');

        $this->assertSame('San Pablo City', $town->fresh()->name);
        $this->assertSame('0917 000 0000', $town->fresh()->hotline_phone);
        $this->assertSame(0, Toda::where('lgu_municipality', self::TOWN)->count());
        $this->assertSame('San Pablo City', $lgu->fresh()->lgu_municipality);
        $this->assertSame(['San Pablo City'], Town::names()->all());

        $this->actingAs($lgu)->get('/town')->assertOk()->assertSee('San Pablo City');
    }

    public function test_waiting_passengers_are_told_once_when_their_town_opens(): void
    {
        $town = Town::where('name', self::TOWN)->sole();
        $town->update(['status' => 'SETUP']);
        $this->waitingDriver();
        $ana = $this->passenger();
        $ana->update(['locale' => 'fil']);
        $ben = User::create(['full_name' => 'Ben Cruz', 'phone_number' => '+639008000003', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $ben->id, 'kyc_tier' => 'TIER_1_BASIC']);

        $this->actingAs($ana, 'sanctum')->postJson('/api/v1/passenger/town-waitlist', ['town' => self::TOWN])
            ->assertCreated()->assertJsonPath('waiting', true);
        $this->postJson('/api/v1/passenger/town-waitlist', ['town' => self::TOWN])->assertCreated();
        $this->postJson('/api/v1/passenger/fare-estimate', $this->trip())->assertStatus(422)->assertJsonPath('town.waiting', true);
        $this->postJson('/api/v1/passenger/town-waitlist', ['town' => 'Nowhere'])->assertNotFound();
        $this->actingAs($ben, 'sanctum')->postJson('/api/v1/passenger/town-waitlist', ['town' => self::TOWN])->assertCreated();
        $this->deleteJson('/api/v1/passenger/town-waitlist', ['town' => self::TOWN])->assertOk()->assertJsonPath('waiting', false);
        $this->assertSame(1, TownWaitlist::count());

        // Saving the town as set up again tells no one; opening it tells Ana, in Filipino.
        $this->actingAs($this->admin)->put("/admin/towns/{$town->id}", ['name' => self::TOWN, 'status' => 'SETUP'])->assertRedirect('/admin/towns');
        $this->assertSame(0, DB::table('user_notifications')->count());
        $this->put("/admin/towns/{$town->id}", ['name' => self::TOWN, 'status' => 'ACTIVE'])
            ->assertSessionHas('status', self::TOWN.' was saved. 1 waiting passenger is being told it is open.');

        $inbox = DB::table('user_notifications')->sole();
        $this->assertSame($ana->id, $inbox->user_id);
        $this->assertSame('Bukas na ang iPasada sa '.self::TOWN, $inbox->title);
        $this->assertNotNull(TownWaitlist::sole()->notified_at);

        // Pausing and reopening does not tell her again, and an open town takes no sign-ups.
        $this->put("/admin/towns/{$town->id}", ['name' => self::TOWN, 'status' => 'PAUSED']);
        $this->put("/admin/towns/{$town->id}", ['name' => self::TOWN, 'status' => 'ACTIVE']);
        $this->assertSame(1, DB::table('user_notifications')->count());
        $this->actingAs($ana, 'sanctum')->postJson('/api/v1/passenger/town-waitlist', ['town' => self::TOWN])
            ->assertStatus(422)->assertJsonPath('reason', 'TOWN_OPEN');
    }

    /** Phase 40.2: the box around the town's terminals, for saving its map. */
    public function test_my_town_gives_the_area_to_save_for_the_map(): void
    {
        $driver = $this->waitingDriver();
        $at = $this->terminal->location;
        $area = $this->actingAs($driver, 'sanctum')->getJson('/api/v1/me/town')->assertOk()->json('town.area');
        $this->assertEqualsWithDelta($at->latitude - 0.03, $area['south'], 0.00001);
        $this->assertEqualsWithDelta($at->longitude + 0.03, $area['east'], 0.00001);

        // A terminal set far away by mistake cannot make the box huge.
        Terminal::create(['toda_id' => $this->terminal->toda_id, 'name' => 'Far stop', 'location' => new Point($at->latitude + 2, $at->longitude, 4326)]);
        $area = $this->getJson('/api/v1/me/town')->json('town.area');
        $this->assertEqualsWithDelta(0.3, $area['north'] - $area['south'], 0.00001);

        // No terminals yet: nothing to save.
        Terminal::query()->delete();
        $this->getJson('/api/v1/me/town')->assertOk()->assertJsonPath('town.area', null);
    }

    /** Phase 36.1: the town's roads where tricycles may not stop, for both apps' maps. */
    public function test_my_town_lists_the_roads_where_tricycles_may_not_stop(): void
    {
        $driver = $this->waitingDriver();
        $box = fn (float $lat) => new Polygon([new LineString([
            new Point($lat, 121.0, 4326), new Point($lat, 121.01, 4326), new Point($lat + 0.01, 121.01, 4326), new Point($lat, 121.0, 4326),
        ], 4326)], 4326);
        RoadRestriction::create(['lgu_municipality' => self::TOWN, 'name' => 'National highway', 'reason' => 'Ordinance 12', 'area' => $box(14.0)]);
        RoadRestriction::create(['lgu_municipality' => self::TOWN, 'name' => 'Old closure', 'area' => $box(14.1), 'ends_at' => now()->subDay()]);
        RoadRestriction::create(['lgu_municipality' => self::TOWN, 'name' => 'Switched off', 'area' => $box(14.2), 'is_active' => false]);
        RoadRestriction::create(['lgu_municipality' => 'Another Town', 'name' => 'Elsewhere', 'area' => $box(14.3)]);

        $list = $this->actingAs($driver, 'sanctum')->getJson('/api/v1/me/town')->assertOk()->json('town.restrictions');
        $this->assertCount(1, $list);
        $this->assertSame(['National highway', 'Ordinance 12', true], [$list[0]['name'], $list[0]['reason'], $list[0]['in_force']]);
        $this->assertEqualsWithDelta([[14.0, 121.0], [14.0, 121.01], [14.01, 121.01]], $list[0]['points'], 0.000001);
    }

    public function test_drivers_and_passengers_see_their_towns_hotline(): void
    {
        Town::where('name', self::TOWN)->update(['hotline_phone' => '0917 555 0100', 'support_email' => 'help@town.example']);
        $driver = $this->waitingDriver();
        $passenger = $this->passenger();
        $expected = ['name' => self::TOWN, 'status' => 'ACTIVE', 'hotline_phone' => '0917 555 0100', 'support_email' => 'help@town.example'];

        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/me/town')->assertOk()->assertJson(['town' => $expected]);

        // A passenger with no rides and no location has no town yet; where they stand decides it.
        $this->actingAs($passenger, 'sanctum')->getJson('/api/v1/me/town')->assertOk()->assertJsonPath('town', null);
        $trip = $this->trip();
        $this->getJson("/api/v1/me/town?latitude={$trip['pickup_latitude']}&longitude={$trip['pickup_longitude']}")
            ->assertOk()->assertJson(['town' => $expected]);
        $this->getJson('/api/v1/me/town?latitude=10')->assertStatus(422);

        // Otherwise their last ride's town.
        $this->book($passenger)->assertCreated();
        $this->getJson('/api/v1/me/town')->assertOk()->assertJsonPath('town.name', self::TOWN);
    }

    public function test_support_deadlines_points_and_capacity_can_differ_by_town(): void
    {
        Town::create(['name' => 'Calauan', 'status' => 'ACTIVE']);
        $town = Town::where('name', self::TOWN)->sole();
        $this->actingAs($this->admin)->put("/admin/towns/{$town->id}", ['name' => self::TOWN, 'status' => 'ACTIVE', 'settings' => [
            'SUPPORT_DEADLINE_HOURS' => '24', 'SUPPORT_SAFETY_DEADLINE_HOURS' => '4', 'REWARD_POINTS_PER_RIDE' => '25', 'STANDARD_PASSENGER_CAPACITY' => '2',
        ]])->assertRedirect('/admin/towns');
        $this->put("/admin/towns/{$town->id}", ['name' => self::TOWN, 'status' => 'ACTIVE', 'settings' => ['STANDARD_PASSENGER_CAPACITY' => '9']])
            ->assertSessionHasErrors('settings.STANDARD_PASSENGER_CAPACITY');

        // The town's own values win; another town, or no town, uses the system settings.
        $this->assertSame(24, ComplaintService::setting('SUPPORT_DEADLINE_HOURS', self::TOWN));
        $this->assertSame(4, ComplaintService::setting('SUPPORT_SAFETY_DEADLINE_HOURS', self::TOWN));
        $this->assertSame(48, ComplaintService::setting('SUPPORT_DEADLINE_HOURS', 'Calauan'));
        $this->assertSame(25, RewardService::setting('REWARD_POINTS_PER_RIDE', self::TOWN));
        $this->assertSame(10, RewardService::setting('REWARD_POINTS_PER_RIDE'));
        $this->assertSame(2, DispatchService::capacity(self::TOWN));
        $this->assertSame(3, DispatchService::capacity('Calauan'));

        // A request about a ride here gets this town's deadline.
        $this->waitingDriver();
        $passenger = $this->passenger();
        $this->book($passenger)->assertCreated();
        $ticket = SupportTicket::create(['user_id' => $passenger->id, 'category' => 'SAFETY', 'message' => 'Something felt unsafe on my ride']);
        app(ComplaintService::class)->open($ticket);
        $this->assertSame(4, (int) round($ticket->created_at->diffInHours($ticket->fresh()->due_at)));
    }

    public function test_towns_are_compared_side_by_side(): void
    {
        Town::create(['name' => 'Calauan', 'status' => 'SETUP']);

        $this->actingAs($this->admin)->get('/admin/towns/compare')->assertOk()
            ->assertSee(self::TOWN)->assertSee('Calauan')->assertSee('Being set up')
            ->assertSee('Completed rides')->assertSee('Commission rate')->assertSee('Fare ordinance')->assertSee('Missing');

        $only = Town::where('name', 'Calauan')->value('id');
        $this->get('/admin/towns/compare?towns[]='.$only)->assertOk()->assertSee('Calauan');

        // Staff with a narrower role do not see the towns pages.
        $support = User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'SUPPORT']);
        $this->actingAs($support)->get('/admin/towns')->assertForbidden();
    }
}
