<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\DriverConductAction;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\RatingFeedback;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DriverComplianceService;
use App\Services\DriverConductService;
use App\Services\PushNotificationService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/** Phase 2: the driver discipline record. */
class DriverConductTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private array $pushes = [];

    private Terminal $terminal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $this->pushes = [];
        $push = \Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('send')->andReturnUsing(function ($user, $title) {
            $this->pushes[] = $title;

            return true;
        });
        $this->app->instance(PushNotificationService::class, $push);
    }

    private function user(UserRole $role, string $name, ?string $todaId = null): User
    {
        return User::create(['full_name' => $name, 'phone_number' => '+6391200000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role, 'toda_id' => $todaId]);
    }

    private function driver(?string $todaId = null): User
    {
        $d = $this->user(UserRole::DRIVER, 'Ramon Dizon');
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'CD'.$this->n, 'license_expiration_date' => now()->addYear()->toDateString(), 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $todaId ?? $this->terminal->toda_id, 'body_number' => 'B-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => 'P-'.$this->n, 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);

        return $d;
    }

    private function lowRatedRide(User $driver): Booking
    {
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $driver->id, 'vehicle_id' => $driver->vehicles()->value('id'),
            'trip_type' => 'IRIDE', 'status' => 'COMPLETED', 'started_at' => now(), 'completed_at' => now()]);
        $pax = $this->user(UserRole::PASSENGER, 'Ana Reyes');
        $t = $this->terminal->location;
        $b = Booking::create(['trip_id' => $trip->id, 'passenger_id' => $pax->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => new Point($t->latitude, $t->longitude, 4326), 'dropoff_location' => new Point($t->latitude + 0.01, $t->longitude, 4326),
            'calculated_fare' => 20, 'boarding_pin' => '1111', 'share_token' => Str::random(64)]);
        RatingFeedback::create(['booking_id' => $b->id, 'passenger_id' => $pax->id, 'driver_id' => $driver->id, 'rating' => 1, 'feedback_text' => 'Drove far too fast.']);

        return $b;
    }

    public function test_the_record_shows_low_ratings_and_admins_can_warn_linking_the_ride(): void
    {
        $driver = $this->driver();
        $ride = $this->lowRatedRide($driver);
        $profile = $driver->driverProfile;
        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

        $this->actingAs($admin)->get("/admin/drivers/{$profile->id}/conduct")->assertOk()->assertSee('1-star rating')->assertSee('Drove far too fast.');
        $this->post("/admin/drivers/{$profile->id}/conduct", ['action' => 'WARNING', 'category' => 'SAFETY', 'reason' => 'Speeding reported by a passenger.', 'booking_id' => $ride->id])
            ->assertRedirect("/admin/drivers/{$profile->id}/conduct");

        $warning = DriverConductAction::firstOrFail();
        $this->assertSame($ride->id, $warning->booking_id);
        $this->assertSame('APPROVED', $profile->fresh()->verification_status);
        $this->assertContains('You received a warning', $this->pushes);

        // The driver sees it, without staff names, and marks it read.
        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/conduct')->assertOk()
            ->assertJsonPath('unread', 1)->assertJsonPath('notices.0.reason', 'Speeding reported by a passenger.')
            ->assertJsonMissingPath('notices.0.issued_by');
        $this->postJson("/api/v1/driver/conduct/{$warning->id}/acknowledge")->assertOk();
        $this->getJson('/api/v1/driver/conduct')->assertJsonPath('unread', 0);
    }

    public function test_a_suspension_removes_the_driver_from_the_queue_and_ends_by_itself(): void
    {
        $driver = $this->driver();
        $profile = $driver->driverProfile;
        $slot = TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $driver->id, 'queue_position' => 1, 'status' => 'WAITING', 'joined_at' => now()]);
        $admin = User::factory()->role(UserRole::ADMIN)->create();

        $this->actingAs($admin)->post("/admin/drivers/{$profile->id}/conduct", ['action' => 'SUSPENSION', 'category' => 'RUDENESS', 'reason' => 'Shouted at a passenger at the terminal.', 'days' => 2])->assertRedirect();
        $this->assertSame('SUSPENDED', $profile->fresh()->verification_status);
        $this->assertTrue((bool) $profile->fresh()->conduct_hold);
        $this->assertSame('SUSPENDED', $slot->fresh()->status);
        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/conduct')->assertJsonPath('active_suspension.category', 'RUDENESS');

        $this->travel(3)->days();
        $this->assertSame(1, app(DriverConductService::class)->liftEnded());
        $this->assertSame('APPROVED', $profile->fresh()->verification_status);
        $this->assertFalse((bool) $profile->fresh()->conduct_hold);
        $this->assertContains('Your suspension has ended', $this->pushes);
    }

    public function test_holds_do_not_cancel_each_other(): void
    {
        $driver = $this->driver();
        $profile = $driver->driverProfile;
        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $this->actingAs($admin)->post("/admin/drivers/{$profile->id}/conduct", ['action' => 'SUSPENSION', 'category' => 'SAFETY', 'reason' => 'Under review after an SOS report.', 'days' => 5])->assertRedirect();

        // An expiry hold lands too; then the paper is renewed while the conduct suspension runs.
        $profile->update(['compliance_hold' => true]);
        $this->assertFalse(app(DriverComplianceService::class)->liftHoldIfClear($profile->fresh()));
        $this->assertSame('SUSPENDED', $profile->fresh()->verification_status);

        // Ending the suspension early now reactivates (the paper is fine again).
        $action = DriverConductAction::firstOrFail();
        $this->post("/admin/conduct/{$action->id}/lift", ['lift_reason' => 'Investigation found no fault.'])->assertRedirect();
        $this->assertSame('APPROVED', $profile->fresh()->verification_status);

        // But a conduct suspension ending while a paper is still expired keeps the driver held.
        $this->post("/admin/drivers/{$profile->id}/conduct", ['action' => 'SUSPENSION', 'category' => 'OTHER', 'reason' => 'A second, separate issue to review.', 'days' => 1])->assertRedirect();
        $profile->fresh()->update(['compliance_hold' => true]);
        $this->travel(2)->days();
        $this->assertSame(0, app(DriverConductService::class)->liftEnded());
        $this->assertSame('SUSPENDED', $profile->fresh()->verification_status);
    }

    public function test_presidents_warn_only_their_own_drivers_and_cannot_suspend(): void
    {
        $mine = $this->driver();
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $other = Toda::create(['name' => 'Other TODA', 'code' => 'OTHER-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326)]);
        $theirs = $this->driver($other->id);
        $president = $this->user(UserRole::TODA_PRESIDENT, 'Pres', $this->terminal->toda_id);
        $this->actingAs($president);

        $this->get("/toda/drivers/{$mine->driverProfile->id}/conduct")->assertOk()->assertSee('Give a warning')->assertDontSee('Suspension length');
        $this->post("/toda/drivers/{$mine->driverProfile->id}/conduct", ['action' => 'WARNING', 'category' => 'OVERCHARGING', 'reason' => 'Asked a passenger for ₱10 more than the fare.'])->assertRedirect();
        $this->post("/toda/drivers/{$mine->driverProfile->id}/conduct", ['action' => 'SUSPENSION', 'category' => 'SAFETY', 'reason' => 'Trying to suspend as a president.', 'days' => 3])->assertSessionHasErrors('action');
        $this->get("/toda/drivers/{$theirs->driverProfile->id}/conduct")->assertForbidden();
        $this->get("/admin/drivers/{$mine->driverProfile->id}/conduct")->assertForbidden();

        $this->assertSame(1, DriverConductAction::count());
        $this->assertSame('APPROVED', $mine->driverProfile->fresh()->verification_status);
    }

    public function test_passengers_cannot_read_conduct_notices(): void
    {
        $this->actingAs($this->user(UserRole::PASSENGER, 'Pia'), 'sanctum')->getJson('/api/v1/driver/conduct')->assertForbidden();
    }
}
