<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\RatingFeedback;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Phase 17: the TODA monthly summary and who is on duty now. */
class TodaToolsTest extends TestCase
{
    use RefreshDatabase;

    private Toda $toda;

    private Terminal $terminal;

    private User $president;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $this->toda = Toda::findOrFail($this->terminal->toda_id);
        $this->president = User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $this->toda->id]);
        $this->driver = User::factory()->role(UserRole::DRIVER)->create(['full_name' => 'Pedro Penduko']);
        DB::table('driver_toda_memberships')->insert(['id' => (string) Str::uuid(), 'driver_id' => $this->driver->id, 'toda_id' => $this->toda->id,
            'body_number' => '042', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function ride(string $status, float $fare = 30, string $tripStatus = 'COMPLETED'): Booking
    {
        $vehicle = Vehicle::where('driver_id', $this->driver->id)->value('id') ?? Vehicle::create(['driver_id' => $this->driver->id, 'plate_number' => 'P-'.Str::random(5), 'mtop_number' => 'M'.Str::random(5),
            'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.Str::random(6), 'engine_number' => 'E'.Str::random(6)])->id;
        $trip = Trip::create(['toda_id' => $this->toda->id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id, 'vehicle_id' => $vehicle,
            'trip_type' => 'IRIDE', 'status' => $tripStatus, 'started_at' => now(), 'completed_at' => $tripStatus === 'COMPLETED' ? now() : null]);
        $p = $this->terminal->location;

        return Booking::create(['trip_id' => $trip->id, 'passenger_id' => User::factory()->role(UserRole::PASSENGER)->create(['full_name' => 'Juana Dela Cruz'])->id,
            'trip_type' => 'IRIDE', 'status' => $status, 'pickup_location' => new Point($p->latitude, $p->longitude, 4326),
            'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326), 'calculated_fare' => $fare, 'discount_amount_applied' => 0,
            'boarding_pin' => '1111', 'share_token' => Str::random(64)]);
    }

    public function test_the_monthly_summary_counts_this_todas_month(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(10)->setTime(9, 0));
        $done = $this->ride('COMPLETED', 30);
        $this->ride('COMPLETED', 25);
        $this->ride('NO_SHOW');
        RatingFeedback::create(['booking_id' => $done->id, 'passenger_id' => $done->passenger_id, 'driver_id' => $this->driver->id, 'rating' => 2]);
        DB::table('driver_activity_days')->insert(['id' => (string) Str::uuid(), 'driver_id' => $this->driver->id, 'day' => today()->toDateString(), 'online_minutes' => 150, 'created_at' => now(), 'updated_at' => now()]);

        $month = now()->format('Y-m');
        $this->actingAs($this->president)->get("/toda/reports/monthly?month={$month}")->assertOk()
            ->assertSee('iPasada monthly summary')->assertSee('Print or save as PDF')
            ->assertSee('Pedro Penduko')->assertSee('₱55.00')->assertSee('1 missed pickups', false)
            ->assertSee('2.00 ★')->assertSee('2.5')
            ->assertDontSee('Juana');

        // A president cannot pick another TODA; an admin can.
        $other = Toda::create(['name' => 'Other TODA', 'code' => 'OTH-01', 'lgu_municipality' => 'Elsewhere', 'boundary_polygon' => $this->toda->boundary_polygon]);
        $this->get("/toda/reports/monthly?month={$month}&toda={$other->id}")->assertSee($this->toda->code)->assertDontSee('OTH-01');
        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create())->get("/admin/reports/monthly?month={$month}&toda={$this->toda->id}")->assertOk()->assertSee('Pedro Penduko');
        $this->get('/admin/reports/monthly')->assertOk()->assertSee('Choose a TODA');
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'toda_monthly_report_viewed', 'model_id' => $this->toda->id]);
    }

    public function test_on_duty_lists_drivers_in_line_and_on_trips(): void
    {
        $this->actingAs($this->president)->get('/toda/on-duty')->assertOk()->assertSee('Nobody is on duty');

        DB::table('terminal_queues')->insert(['id' => (string) Str::uuid(), 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id,
            'queue_position' => 1, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()->subMinutes(10), 'created_at' => now(), 'updated_at' => now()]);
        $this->get('/toda/on-duty')->assertOk()->assertSee('Pedro Penduko')->assertSee('In line')->assertSee('No signal for 5+ minutes')->assertSee('Message all drivers');

        $this->ride('ACCEPTED', 30, 'IN_PROGRESS');
        $this->get('/toda/on-duty')->assertSee('On a trip');
        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create())->get('/toda/on-duty')->assertForbidden();
    }
}
