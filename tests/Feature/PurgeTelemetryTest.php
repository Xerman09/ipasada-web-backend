<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\SosIncident;
use App\Models\Terminal;
use App\Models\Trip;
use App\Models\TripLocationTrack;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\DriverBookingView;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

class PurgeTelemetryTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $this->driver = User::create(['full_name' => 'Purge Driver', 'phone_number' => '+639009000001', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $this->driver->id, 'license_number' => 'PRG1', 'verification_status' => 'APPROVED']);
        Vehicle::create(['driver_id' => $this->driver->id, 'plate_number' => '900-PRG', 'mtop_number' => 'M', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C', 'engine_number' => 'E']);
    }

    private function trip(string $status = 'COMPLETED'): Trip
    {
        return Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id,
            'vehicle_id' => $this->driver->vehicles()->value('id'), 'trip_type' => 'IRIDE', 'status' => $status]);
    }

    private function tracks(Trip $trip, int $daysAgo, int $count = 3): void
    {
        $p = $this->terminal->location;
        foreach (range(1, $count) as $i) {
            TripLocationTrack::create(['trip_id' => $trip->id, 'driver_id' => $this->driver->id, 'location' => new Point($p->latitude, $p->longitude, 4326),
                'recorded_at' => now()->subDays($daysAgo)->subMinutes($i)]);
        }
    }

    private function sos(Trip $trip): void
    {
        SosIncident::create(['trip_id' => $trip->id, 'reported_by_user_id' => $this->driver->id, 'location' => $this->terminal->location, 'status' => 'RESOLVED']);
    }

    public function test_tracks_older_than_90_days_are_deleted_but_sos_trips_are_kept(): void
    {
        $old = $this->trip();
        $this->tracks($old, 120);
        $recent = $this->trip();
        $this->tracks($recent, 30);
        $evidence = $this->trip();
        $this->tracks($evidence, 200);
        $this->sos($evidence);
        $edge = $this->trip();
        $this->tracks($edge, 89, 1);   // 89 days old: still within retention

        // An SOS without a trip must not shield anything (the NOT IN NULL trap).
        SosIncident::create(['trip_id' => null, 'reported_by_user_id' => $this->driver->id, 'location' => $this->terminal->location, 'status' => 'FALSE_ALARM']);

        $this->artisan('itrike:purge-telemetry')->expectsOutputToContain('Deleted 3 track point(s) older than 90 days; 3 kept for SOS incidents.')->assertSuccessful();

        $this->assertSame(0, TripLocationTrack::where('trip_id', $old->id)->count());
        $this->assertSame(3, TripLocationTrack::where('trip_id', $recent->id)->count());
        $this->assertSame(3, TripLocationTrack::where('trip_id', $evidence->id)->count());
        $this->assertSame(1, TripLocationTrack::where('trip_id', $edge->id)->count());
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'telemetry_purged']);
    }

    public function test_dry_run_deletes_nothing_and_a_second_run_finds_nothing(): void
    {
        $this->tracks($this->trip(), 100, 4);

        $this->artisan('itrike:purge-telemetry --dry-run')->expectsOutputToContain('[dry run] 4 track point(s)')->assertSuccessful();
        $this->assertSame(4, TripLocationTrack::count());

        $this->artisan('itrike:purge-telemetry')->assertSuccessful();
        $this->artisan('itrike:purge-telemetry')->expectsOutputToContain('Deleted 0 track point(s)')->assertSuccessful();
        $this->assertSame(0, TripLocationTrack::count());
    }

    public function test_it_runs_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'itrike:purge-telemetry'));

        $this->assertNotNull($event);
        $this->assertSame('30 2 * * *', $event->expression);
    }

    // --- Driver-facing anonymisation -----------------------------------------------------------

    private function booking(Trip $trip, string $status, ?int $hoursAgo): Booking
    {
        $passenger = User::create(['full_name' => 'Maria Clara Santos', 'phone_number' => '+6390090001'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        $p = $this->terminal->location;

        return Booking::create(['trip_id' => $trip->id, 'passenger_id' => $passenger->id, 'trip_type' => 'IRIDE',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326),
            'pickup_address' => '12 Rizal St.', 'dropoff_address' => 'Municipal Hall', 'origin_municipality' => 'Sample Town', 'calculated_fare' => 25,
            'boarding_pin' => '1234', 'share_token' => Str::random(64), 'status' => $status,
            'dropped_off_at' => $hoursAgo === null ? null : now()->subHours($hoursAgo)]);
    }

    public function test_drivers_see_passenger_details_only_for_24_hours_after_a_ride(): void
    {
        $fresh = $this->booking($this->trip(), 'COMPLETED', 3);
        $old = $this->booking($this->trip(), 'COMPLETED', 30);
        $riding = $this->booking($this->trip('IN_PROGRESS'), 'BOARDED', null);

        $res = $this->actingAs($this->driver, 'sanctum')->getJson('/api/v1/driver/trips')->assertOk()->assertJsonPath('meta.total', 3);
        $views = collect($res->json('data'))->flatMap(fn ($t) => $t['bookings'])->keyBy('id');

        $this->assertSame(['name' => 'Maria'], $views[$fresh->id]['passenger'], 'first name only, never the full name');
        $this->assertSame('12 Rizal St.', $views[$fresh->id]['pickup']['address']);
        $this->assertFalse($views[$riding->id]['anonymised']);

        $this->assertTrue($views[$old->id]['anonymised']);
        $this->assertSame(['name' => 'Passenger'], $views[$old->id]['passenger']);
        $this->assertNull($views[$old->id]['pickup']);
        $this->assertNull($views[$old->id]['dropoff']);
        $this->assertSame('Sample Town', $views[$old->id]['area']);
        $this->assertSame(25.0, (float) $views[$old->id]['fare']);

        $body = $res->getContent();
        $this->assertStringNotContainsString('Santos', $body);
        $this->assertStringNotContainsString($old->passenger->phone_number, $body);
        $this->assertStringNotContainsString('1234', json_encode($views[$old->id]), 'no PIN either');

        // The data itself is untouched; only the driver's view is reduced.
        $this->assertSame('12 Rizal St.', $old->fresh()->pickup_address);
    }

    public function test_the_24_hour_line(): void
    {
        $trip = $this->trip();
        $this->assertFalse(DriverBookingView::isAnonymised($this->booking($trip, 'COMPLETED', 23)));
        $this->assertTrue(DriverBookingView::isAnonymised($this->booking($trip, 'COMPLETED', 25)));
        $this->assertTrue(DriverBookingView::isAnonymised($this->booking($trip, 'NO_SHOW', 25)));
    }

    public function test_drivers_only_see_their_own_trips(): void
    {
        $this->booking($this->trip(), 'COMPLETED', 1);
        $other = User::create(['full_name' => 'Other', 'phone_number' => '+639009000099', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $other->id, 'license_number' => 'PRG2', 'verification_status' => 'APPROVED']);

        $this->actingAs($other, 'sanctum')->getJson('/api/v1/driver/trips')->assertOk()->assertJsonPath('meta.total', 0);
    }
}
