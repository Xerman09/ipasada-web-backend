<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\BookingDispatchUpdated;
use App\Events\DispatchOfferSent;
use App\Events\TerminalQueueUpdated;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\PassengerProfile;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Toda;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\TodaAreaService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/**
 * TODA areas: only the TODA whose area holds the pickup serves the ride, unless it lets the
 * town's other TODAs help when it has no driver waiting.
 */
class TodaAreaTest extends TestCase
{
    use RefreshDatabase;

    private Toda $home;

    private Terminal $homeTerminal;

    private Toda $north;

    private Terminal $northTerminal;

    private int $n = 0;

    /** @var list<string> */
    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila'));
        Event::fake([DispatchOfferSent::class, TerminalQueueUpdated::class, BookingDispatchUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);

        // Home TODA: a box of +/-0.01 degrees around its terminal (from the seeder).
        $this->homeTerminal = Terminal::firstOrFail();
        $this->home = $this->homeTerminal->toda;
        $t = $this->homeTerminal->location;

        // North TODA, same town: the box just north of home's, sharing its edge.
        $this->north = Toda::create([
            'name' => 'North Hills TODA', 'code' => 'NTH-01', 'lgu_municipality' => $this->home->lgu_municipality,
            'boundary_polygon' => self::box($t->latitude + 0.01, $t->latitude + 0.03, $t->longitude - 0.01, $t->longitude + 0.01),
        ]);
        $this->northTerminal = Terminal::create([
            'toda_id' => $this->north->id, 'name' => 'North Chapel Terminal',
            'location' => new Point($t->latitude + 0.011, $t->longitude, 4326), 'geofence_radius_meters' => 60, 'is_active' => true,
        ]);
        foreach (['IRIDE', 'WERIDE'] as $type) {
            $rule = $this->home->fareRules()->where('trip_type', $type)->first()?->replicate();
            $rule?->fill(['toda_id' => $this->north->id])->save();
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->redisKeys as $k) {
            Redis::del($k);
        }
        parent::tearDown();
    }

    private static function box(float $south, float $north, float $west, float $east): Polygon
    {
        $ring = [[$south, $west], [$south, $east], [$north, $east], [$north, $west], [$south, $west]];

        return new Polygon([new LineString(array_map(fn ($p) => new Point($p[0], $p[1], 4326), $ring), 4326)], 4326);
    }

    private function driver(Terminal $terminal, int $position = 1): User
    {
        $n = ++$this->n;
        $d = User::create(['full_name' => "Driver {$n}", 'phone_number' => '+6390050000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'TA'.$n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $terminal->toda_id, 'body_number' => 'TA-'.$n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (700 + $n).'-ARE', 'mtop_number' => 'M'.$n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$n, 'engine_number' => 'E'.$n]);
        TerminalQueue::create(['terminal_id' => $terminal->id, 'driver_id' => $d->id, 'queue_position' => $position, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);

        return $d;
    }

    private function passenger(): User
    {
        $p = User::create(['full_name' => 'Rider', 'phone_number' => '+639005000099', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $p->id, 'kyc_tier' => 'TIER_2_VERIFIED']);

        return $p;
    }

    private function trip(float $lat, float $lng): array
    {
        return [
            'pickup_latitude' => $lat, 'pickup_longitude' => $lng, 'dropoff_latitude' => $lat - 0.004, 'dropoff_longitude' => $lng,
            'booker_latitude' => $lat, 'booker_longitude' => $lng, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false, 'payment_method' => 'CASH',
        ];
    }

    private function book(User $passenger, float $lat, float $lng): TestResponse
    {
        $key = (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$passenger->id.':'.hash('sha256', $key);

        return $this->actingAs($passenger, 'sanctum')->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/passenger/bookings', ['trip_type' => 'IRIDE'] + $this->trip($lat, $lng));
    }

    /** Inside home's area, right by its northern edge: north's terminal is far nearer than home's. */
    private function borderPickup(): array
    {
        $t = $this->homeTerminal->location;

        return [$t->latitude + 0.0095, $t->longitude];
    }

    public function test_the_pickup_area_decides_the_toda_even_when_another_terminal_is_nearer(): void
    {
        $homeDriver = $this->driver($this->homeTerminal);
        $this->driver($this->northTerminal);
        [$lat, $lng] = $this->borderPickup();

        $this->actingAs($this->passenger(), 'sanctum')->postJson('/api/v1/passenger/fare-estimate', $this->trip($lat, $lng))
            ->assertOk()->assertJsonPath('toda.id', $this->home->id)->assertJsonPath('terminal.id', $this->homeTerminal->id);

        $this->book(User::where('role', 'PASSENGER')->firstOrFail(), $lat, $lng)->assertCreated();
        $this->assertSame($homeDriver->id, TerminalQueue::where('status', 'OFFERED')->value('driver_id'));
    }

    public function test_a_toda_with_no_driver_waiting_keeps_its_area_unless_neighbours_may_help(): void
    {
        $northDriver = $this->driver($this->northTerminal);
        $passenger = $this->passenger();
        [$lat, $lng] = $this->borderPickup();

        // Strict by default: the north driver is not offered a pickup in home's area.
        $this->book($passenger, $lat, $lng)->assertConflict()->assertJsonPath('reason', 'NO_DRIVER_AVAILABLE')
            ->assertJsonPath('message', "No {$this->home->name} tricycle is free right now. Try again in a few minutes.");
        $this->assertSame(0, Booking::count());

        // Home lets neighbours help: now the north driver gets it.
        $this->home->update(['neighbors_can_help' => true]);
        $this->book($passenger, $lat, $lng)->assertCreated();
        $this->assertSame($northDriver->id, TerminalQueue::where('status', 'OFFERED')->value('driver_id'));
    }

    public function test_neighbours_only_help_inside_the_same_town(): void
    {
        $this->north->update(['lgu_municipality' => 'Another Town']);
        $this->home->update(['neighbors_can_help' => true]);
        $this->driver($this->northTerminal);
        [$lat, $lng] = $this->borderPickup();

        $this->book($this->passenger(), $lat, $lng)->assertConflict()->assertJsonPath('reason', 'NO_DRIVER_AVAILABLE');
    }

    public function test_a_pickup_outside_every_toda_area_is_refused(): void
    {
        $this->driver($this->homeTerminal);
        $t = $this->homeTerminal->location;
        // South of home's area, but within 5 km of its terminal.
        [$lat, $lng] = [$t->latitude - 0.02, $t->longitude];

        $this->actingAs($passenger = $this->passenger(), 'sanctum')->postJson('/api/v1/passenger/fare-estimate', $this->trip($lat, $lng))
            ->assertUnprocessable()->assertJsonPath('reason', 'OUTSIDE_SERVICE_AREA');
        $this->book($passenger, $lat, $lng)->assertUnprocessable()->assertJsonPath('reason', 'OUTSIDE_SERVICE_AREA')
            ->assertJsonPath('message', TodaAreaService::OUTSIDE_AREA_MESSAGE);
    }

    public function test_a_toda_cannot_book_a_phoned_in_pickup_outside_its_own_area(): void
    {
        $this->driver($this->homeTerminal);
        $president = User::where('role', 'TODA_PRESIDENT')->where('toda_id', $this->home->id)->firstOrFail();
        $t = $this->northTerminal->location;

        $this->actingAs($president)->from('/toda/book')->post('/toda/book', [
            'channel' => 'HOTLINE', 'terminal_id' => '', 'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude - 0.01, 'dropoff_longitude' => $t->longitude, 'contact_name' => 'Nena Santos', 'contact_phone' => '0917 123 4567',
        ])->assertRedirect('/toda/book')->assertSessionHasErrors('pickup_latitude');
        $this->assertSame(0, Booking::count());
    }

    public function test_president_and_admin_can_switch_neighbour_help_and_admins_see_area_problems(): void
    {
        $president = User::where('role', 'TODA_PRESIDENT')->where('toda_id', $this->home->id)->firstOrFail();
        $this->actingAs($president)->from('/toda/fares')->put('/toda/area', ['neighbors_can_help' => '1'])->assertRedirect('/toda/fares');
        $this->assertTrue($this->home->fresh()->neighbors_can_help);
        $this->put('/toda/area', ['neighbors_can_help' => '0']);
        $this->assertFalse($this->home->fresh()->neighbors_can_help);

        // An overlapping area and a terminal outside its own area are flagged on the TODAs page.
        $t = $this->homeTerminal->location;
        $this->north->update(['boundary_polygon' => self::box($t->latitude + 0.005, $t->latitude + 0.03, $t->longitude - 0.01, $t->longitude + 0.01)]);
        $this->northTerminal->update(['location' => new Point($t->latitude + 0.05, $t->longitude, 4326)]);

        $this->app['auth']->forgetGuards();
        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->actingAs($admin)->get('/admin/todas')->assertOk()->assertSee('Check the TODA areas')
            ->assertSeeInOrder(['The areas of', 'overlap'], false)->assertSee($this->home->name)
            ->assertSee("North Chapel Terminal is outside the area of {$this->north->name}", false);
    }
}
