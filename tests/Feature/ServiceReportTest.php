<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DriverActivityTracker;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/** Portal → Demand and service (admins: every TODA; presidents: their own). */
class ServiceReportTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
    }

    private function user(UserRole $role, string $name, ?string $todaId = null): User
    {
        return User::create(['full_name' => $name, 'phone_number' => '+6391600000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role, 'toda_id' => $todaId]);
    }

    private function driver(Terminal $terminal, string $name): User
    {
        $d = $this->user(UserRole::DRIVER, $name);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'L'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $terminal->toda_id, 'body_number' => 'B-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => 'P-'.$this->n, 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);

        return $d;
    }

    /** A trip with one booking booked at $at; a completed one took 5 min to arrive, 8 to board, 12 to ride. */
    private function ride(User $driver, Terminal $terminal, string $at, string $status = 'COMPLETED'): void
    {
        $t = Carbon::parse($at);
        $trip = Trip::create(['toda_id' => $terminal->toda_id, 'terminal_id' => $terminal->id, 'driver_id' => $driver->id, 'vehicle_id' => $driver->vehicles()->value('id'),
            'trip_type' => 'IRIDE', 'status' => $status === 'COMPLETED' ? 'COMPLETED' : 'CANCELLED',
            'started_at' => $t->copy()->addMinutes(8), 'completed_at' => $status === 'COMPLETED' ? $t->copy()->addMinutes(20) : null]);
        $this->booking($terminal, $at, $status, $trip->id)->forceFill(array_filter([
            'driver_arrived_at' => $t->copy()->addMinutes(5),
            'boarded_at' => $status === 'COMPLETED' ? $t->copy()->addMinutes(8) : null,
            'dropped_off_at' => $status === 'COMPLETED' ? $t->copy()->addMinutes(20) : null,
        ]))->save();
    }

    private function booking(Terminal $terminal, string $at, string $status = 'PENDING', ?string $tripId = null): Booking
    {
        $p = $terminal->location;
        $b = Booking::create(['trip_id' => $tripId, 'passenger_id' => $this->user(UserRole::PASSENGER, 'Pax')->id, 'trip_type' => 'IRIDE', 'status' => $status,
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326),
            'pickup_address' => 'Near '.$terminal->name, 'calculated_fare' => 20, 'boarding_pin' => '1111', 'share_token' => Str::random(64)]);
        $b->forceFill(['created_at' => $at])->save();

        return $b;
    }

    private function otherTerminal(): Terminal
    {
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $toda = Toda::create(['name' => 'Other TODA', 'code' => 'OTHER-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326)]);

        return Terminal::create(['toda_id' => $toda->id, 'name' => 'Other Terminal', 'location' => $p(14.15, 121.15), 'geofence_radius_meters' => 50]);
    }

    public function test_tracker_counts_each_minute_once(): void
    {
        $driver = $this->driver(Terminal::firstOrFail(), 'Tracked');
        $tracker = app(DriverActivityTracker::class);
        $at = Carbon::parse('2026-11-10 07:15:10', 'Asia/Manila');

        $tracker->touch($driver->id, $at);
        $tracker->touch($driver->id, $at->copy()->addSeconds(30)); // same minute
        $tracker->touch($driver->id, $at->copy()->addMinute());
        $tracker->touch($driver->id, Carbon::parse('2026-11-11 07:00:00', 'Asia/Manila'));

        $this->assertSame(2, (int) DB::table('driver_activity_days')->where('driver_id', $driver->id)->where('day', '2026-11-10')->value('online_minutes'));
        $this->assertSame(1, (int) DB::table('driver_activity_days')->where('driver_id', $driver->id)->where('day', '2026-11-11')->value('online_minutes'));
    }

    public function test_admins_see_demand_service_and_driver_activity(): void
    {
        $home = Terminal::firstOrFail();
        $other = $this->otherTerminal();
        $a = $this->driver($home, 'Ana Driver');
        $b = $this->driver($other, 'Ben Driver');
        $this->ride($a, $home, '2026-11-10 10:05:00');               // Tuesday 10am
        $this->ride($a, $home, '2026-11-10 10:40:00', 'CANCELLED');
        $this->ride($b, $other, '2026-11-14 18:00:00');              // Saturday 6pm
        $this->booking($home, '2026-11-12 07:00:00');                 // never got a driver
        $this->ride($a, $home, '2026-10-01 10:00:00');               // outside the range
        DB::table('driver_activity_days')->insert(['id' => (string) Str::uuid(), 'driver_id' => $a->id, 'day' => '2026-11-10', 'online_minutes' => 120, 'created_at' => now(), 'updated_at' => now()]);

        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $res = $this->actingAs($admin)->get('/admin/reports/service?from=2026-11-01&to=2026-11-30')->assertOk()
            ->assertSee('When people book')->assertSee('OTHER-01')->assertSee('Ana Driver')->assertSee('Near '.$home->name)
            ->assertSee('1 more booking never got a driver');

        $res->assertViewHas('heat', fn ($h) => $h[2][10] === 2 && $h[6][18] === 1 && $h[4][7] === 1 && array_sum(array_map('array_sum', $h)) === 4);
        $res->assertViewHas('service', function ($rows) use ($home) {
            $r = $rows->firstWhere('toda', Toda::find($home->toda_id)->code);

            return $r['bookings'] === 2 && $r['completed'] === 1 && $r['cancelled'] === 1 && $r['completion_rate'] == 50
                && $r['wait_arrive'] == 5.0 && $r['wait_board'] == 8.0 && $r['ride_minutes'] == 12.0;
        });
        $res->assertViewHas('drivers', function ($rows) {
            $ana = $rows->firstWhere('driver', 'Ana Driver');

            return $ana['online_hours'] == 2.0 && $ana['trips'] === 1 && $ana['passengers'] === 1 && $ana['busy_share'] === 10;
        });

        $this->get('/admin/reports/service?from=2026-11-01&to=2026-11-30&toda='.$other->toda_id)
            ->assertViewHas('heat', fn ($h) => array_sum(array_map('array_sum', $h)) === 1)
            ->assertDontSee('Ana Driver');
    }

    public function test_presidents_only_see_their_toda_and_csv_downloads(): void
    {
        $home = Terminal::firstOrFail();
        $other = $this->otherTerminal();
        $this->ride($this->driver($home, 'Ana Driver'), $home, '2026-11-10 10:05:00');
        $this->ride($this->driver($other, 'Ben Driver'), $other, '2026-11-10 11:00:00');

        $president = $this->user(UserRole::TODA_PRESIDENT, 'Pres', $home->toda_id);
        $this->actingAs($president)->get('/toda/reports/service?from=2026-11-01&to=2026-11-30&toda='.$other->toda_id)->assertOk()
            ->assertSee('Ana Driver')->assertDontSee('Ben Driver')->assertDontSee('OTHER-01');

        $csv = $this->get('/toda/reports/service?from=2026-11-01&to=2026-11-30&format=csv&table=service');
        $csv->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $body = $csv->streamedContent();
        $this->assertStringContainsString('TODA,"Bookings with a driver"', $body);
        $this->assertStringContainsString(',1,1,0,0,100,5,8,12', $body);
        $this->assertStringNotContainsString('OTHER-01', $body);

        $drivers = $this->get('/toda/reports/service?from=2026-11-01&to=2026-11-30&format=csv&table=drivers')->streamedContent();
        $this->assertStringContainsString('"Ana Driver",0,1,1,0.2,', $drivers);
        $this->assertStringNotContainsString('Ben Driver', $drivers);

        $this->get('/admin/reports/service')->assertForbidden();
    }
}
