<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\DriverProfile;
use App\Models\RatingFeedback;
use App\Models\SystemActivityLog;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/** Portal → People → Rides log. */
class RideLogTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private User $admin;

    private User $driver;

    private Terminal $terminal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $this->admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->driver = $this->user(UserRole::DRIVER, 'Ramon Dizon');
        DriverProfile::create(['user_id' => $this->driver->id, 'license_number' => 'RL1', 'verification_status' => 'APPROVED']);
        Vehicle::create(['driver_id' => $this->driver->id, 'plate_number' => '808-RLG', 'make_model' => 'Honda TMX', 'mtop_number' => 'M8', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C8', 'engine_number' => 'E8']);
    }

    private function user(UserRole $role, string $name): User
    {
        return User::create(['full_name' => $name, 'phone_number' => '+6391800000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role]);
    }

    private function ride(User $passenger, string $status, string $dropoff, bool $withTrip = true, int $daysAgo = 0): Booking
    {
        $trip = $withTrip ? Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id,
            'vehicle_id' => $this->driver->vehicles()->value('id'), 'trip_type' => 'IRIDE', 'status' => 'COMPLETED', 'started_at' => now(), 'completed_at' => now()]) : null;
        $t = $this->terminal->location;
        $b = Booking::create(['trip_id' => $trip?->id, 'passenger_id' => $passenger->id, 'trip_type' => 'IRIDE', 'status' => $status,
            'pickup_location' => new Point($t->latitude, $t->longitude, 4326), 'dropoff_location' => new Point($t->latitude + 0.01, $t->longitude, 4326),
            'dropoff_address' => $dropoff, 'calculated_fare' => 20, 'boarding_pin' => '4821', 'share_token' => Str::random(64),
            'boarded_at' => $status === 'COMPLETED' ? now()->subMinutes(10) : null, 'dropped_off_at' => $status === 'COMPLETED' ? now() : null]);
        $b->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        return $b;
    }

    public function test_the_log_filters_by_status_date_and_search_and_sums_fares(): void
    {
        $ana = $this->user(UserRole::PASSENGER, 'Ana Reyes');
        $ben = $this->user(UserRole::PASSENGER, 'Ben Cruz');
        $this->ride($ana, 'COMPLETED', 'Public Market');
        $this->ride($ben, 'NO_SHOW', 'Municipal Hall');
        $this->ride($ben, 'COMPLETED', 'Old Church', daysAgo: 30);
        $this->actingAs($this->admin);

        $this->get('/admin/rides')->assertOk()->assertSee('Public Market')->assertSee('Municipal Hall')->assertDontSee('Old Church')
            ->assertSee('₱20.00', false);
        $this->get('/admin/rides?status=NO_SHOW')->assertSee('Municipal Hall')->assertDontSee('Public Market');
        $this->get('/admin/rides?q=808-RLG')->assertSee('Public Market');
        $this->get('/admin/rides?q=ana')->assertSee('Public Market')->assertDontSee('Municipal Hall');
        $this->get('/admin/rides?from='.now()->subDays(40)->format('Y-m-d'))->assertSee('Old Church');
        $this->get('/admin/rides?from=garbage&status=NOPE')->assertOk();
    }

    public function test_a_ride_page_shows_timeline_offers_and_rating_but_never_the_pin(): void
    {
        $ana = $this->user(UserRole::PASSENGER, 'Ana Reyes');
        $ride = $this->ride($ana, 'COMPLETED', 'Public Market');
        DispatchLog::create(['booking_id' => $ride->id, 'driver_id' => $this->driver->id, 'offered_at' => now()->subMinutes(20), 'responded_at' => now()->subMinutes(19), 'outcome' => 'ACCEPTED']);
        RatingFeedback::create(['booking_id' => $ride->id, 'passenger_id' => $ana->id, 'driver_id' => $this->driver->id, 'rating' => 4, 'feedback_text' => 'Polite and careful.']);

        $this->actingAs($this->admin)->get("/admin/rides/{$ride->id}")->assertOk()
            ->assertSee('Ramon Dizon')->assertSee('808-RLG')->assertSee('Driver accepted')->assertSee('Passenger boarded')
            ->assertSee('Polite and careful.')->assertSee('Ana Reyes')
            ->assertDontSee('4821');
        $this->assertTrue(SystemActivityLog::where('action', 'ride_viewed')->exists());

        // A booking that never got a driver still opens.
        $this->get('/admin/rides/'.$this->ride($ana, 'CANCELLED', 'Plaza', withTrip: false)->id)->assertOk()->assertSee('Not assigned');
    }

    public function test_only_admins_can_open_it(): void
    {
        $this->get('/admin/rides')->assertRedirect('/login');
        $this->actingAs(User::factory()->role(UserRole::TODA_PRESIDENT)->create())->get('/admin/rides')->assertForbidden();
    }

    public function test_a_president_sees_only_their_todas_rides_without_passenger_numbers(): void
    {
        $ana = $this->user(UserRole::PASSENGER, 'Ana Reyes');
        $mine = $this->ride($ana, 'COMPLETED', 'Public Market');
        $unassigned = $this->ride($ana, 'CANCELLED', 'Nowhere Plaza', withTrip: false);

        // Another TODA's ride.
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $otherToda = Toda::create(['name' => 'Other TODA', 'code' => 'OTHER-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326)]);
        $theirs = $this->ride($ana, 'COMPLETED', 'Their Market');
        $theirs->trip->update(['toda_id' => $otherToda->id]);

        $president = User::create(['full_name' => 'Pres', 'phone_number' => '+639180000099', 'password' => 'unused-password', 'role' => UserRole::TODA_PRESIDENT, 'toda_id' => $this->terminal->toda_id]);
        $this->actingAs($president);

        $this->get('/toda/rides?toda='.$otherToda->id)->assertOk()
            ->assertSee('Public Market')->assertDontSee('Their Market')->assertDontSee('Nowhere Plaza')
            ->assertDontSee($ana->phone_number);
        $this->get("/toda/rides/{$mine->id}")->assertOk()->assertSee('Ramon Dizon')->assertSee('Ana Reyes')
            ->assertDontSee($ana->phone_number)->assertDontSee('Booking risk score')->assertDontSee('4821');
        $this->get("/toda/rides/{$theirs->id}")->assertForbidden();
        $this->get("/toda/rides/{$unassigned->id}")->assertForbidden();
    }
}
