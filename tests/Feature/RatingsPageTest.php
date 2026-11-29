<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\RatingFeedback;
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

/** Portal → Ratings and feedback (admins) and Driver ratings (TODA presidents). */
class RatingsPageTest extends TestCase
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

    private function driver(string $name, Terminal $terminal): User
    {
        $d = $this->user(UserRole::DRIVER, $name);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'L'.$this->n, 'verification_status' => 'APPROVED']);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => 'P-'.$this->n, 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);

        return $d;
    }

    private function rate(User $driver, Terminal $terminal, int $stars, ?string $comment = null): void
    {
        $trip = Trip::create(['toda_id' => $terminal->toda_id, 'terminal_id' => $terminal->id, 'driver_id' => $driver->id, 'vehicle_id' => $driver->vehicles()->value('id'),
            'trip_type' => 'IRIDE', 'status' => 'COMPLETED', 'started_at' => now(), 'completed_at' => now()]);
        $pax = $this->user(UserRole::PASSENGER, 'Pax '.$this->n);
        $t = $terminal->location;
        $b = Booking::create(['trip_id' => $trip->id, 'passenger_id' => $pax->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => new Point($t->latitude, $t->longitude, 4326), 'dropoff_location' => new Point($t->latitude + 0.01, $t->longitude, 4326),
            'calculated_fare' => 20, 'boarding_pin' => '1111', 'share_token' => Str::random(64)]);
        RatingFeedback::create(['booking_id' => $b->id, 'passenger_id' => $pax->id, 'driver_id' => $driver->id, 'rating' => $stars, 'feedback_text' => $comment]);
    }

    private function otherTerminal(): Terminal
    {
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $toda = Toda::create(['name' => 'Other TODA', 'code' => 'OTHER-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326)]);

        return Terminal::create(['toda_id' => $toda->id, 'name' => 'Other Terminal', 'location' => $p(14.15, 121.15), 'geofence_radius_meters' => 50]);
    }

    public function test_admins_see_averages_flags_and_comments(): void
    {
        $home = Terminal::firstOrFail();
        $good = $this->driver('Good Driver', $home);
        $rough = $this->driver('Rough Driver', $home);
        $this->rate($good, $home, 5, 'Very polite.');
        $this->rate($good, $home, 4);
        $this->rate($rough, $home, 1, 'Drove too fast on the highway.');
        $this->rate($rough, $home, 3);

        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $res = $this->actingAs($admin)->get('/admin/ratings')->assertOk()
            ->assertSee('3.25 ★', false)
            ->assertSee('Rough Driver')->assertSee('Needs attention')
            ->assertSee('Drove too fast on the highway.')->assertSee('Open ride');
        // Lowest average first.
        $this->assertLessThan(strpos($res->getContent(), 'Good Driver'), strpos($res->getContent(), 'Rough Driver'));

        $this->get('/admin/ratings?stars=LOW')->assertSee('Drove too fast')->assertDontSee('Very polite.');
        $this->get('/admin/ratings?q=good')->assertSee('Very polite.')->assertDontSee('Drove too fast');
    }

    public function test_a_president_sees_only_their_own_toda_without_passenger_names(): void
    {
        $home = Terminal::firstOrFail();
        $other = $this->otherTerminal();
        $mine = $this->driver('Our Driver', $home);
        $theirs = $this->driver('Their Driver', $other);
        $this->rate($mine, $home, 2, 'Late pickup.');
        $this->rate($theirs, $other, 1, 'Rude to me.');

        $president = $this->user(UserRole::TODA_PRESIDENT, 'Pres', $home->toda_id);
        $this->actingAs($president)->get('/toda/ratings?toda='.$other->toda_id)->assertOk()
            ->assertSee('Our Driver')->assertSee('Late pickup.')
            ->assertDontSee('Their Driver')->assertDontSee('Rude to me.')
            ->assertDontSee('Pax ')->assertDontSee('Open ride');
    }

    public function test_access(): void
    {
        $this->get('/admin/ratings')->assertRedirect('/login');
        $president = $this->user(UserRole::TODA_PRESIDENT, 'Pres', Terminal::firstOrFail()->toda_id);
        $this->actingAs($president)->get('/admin/ratings')->assertForbidden();
    }
}
