<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\PassengerProfile;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

class RbacTest extends TestCase
{
    use RefreshDatabase;

    private int $phone = 0;

    private Toda $toda;

    private Toda $otherToda;

    private Terminal $terminal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->toda = Toda::firstOrFail();
        $this->terminal = Terminal::where('toda_id', $this->toda->id)->firstOrFail();

        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $this->otherToda = Toda::create([
            'name' => 'Other TODA', 'code' => 'OTHER-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326),
        ]);

        // Throwaway routes to exercise the middleware the way API routes will use it.
        Route::middleware(['api', 'auth:sanctum', 'driver.approved'])->get('/api/test/driver-only', fn () => ['ok' => true]);
        Route::middleware(['api', 'auth:sanctum', 'role:PASSENGER'])->get('/api/test/passenger-only', fn () => ['ok' => true]);
    }

    private function user(UserRole $role, ?string $todaId = null): User
    {
        return User::create([
            'full_name' => $role->value.' '.(++$this->phone), 'phone_number' => '+6391900000'.str_pad((string) $this->phone, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => $role, 'toda_id' => $todaId, 'phone_verified_at' => now(),
        ]);
    }

    private function driver(string $status, ?Toda $toda = null): User
    {
        $driver = $this->user(UserRole::DRIVER);
        DriverProfile::create(['user_id' => $driver->id, 'license_number' => 'L'.$this->phone, 'verification_status' => $status]);
        if ($toda) {
            DriverTodaMembership::create(['driver_id' => $driver->id, 'toda_id' => $toda->id, 'body_number' => 'B'.$this->phone]);
        }

        return $driver;
    }

    private function vehicle(User $driver): Vehicle
    {
        return Vehicle::create([
            'driver_id' => $driver->id, 'plate_number' => 'P'.$this->phone.'X', 'mtop_number' => 'M'.$this->phone,
            'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->phone, 'engine_number' => 'E'.$this->phone,
        ]);
    }

    private function booking(User $passenger, ?User $driver = null, string $status = 'PENDING'): Booking
    {
        $trip = $driver ? Trip::create([
            'toda_id' => $this->toda->id, 'terminal_id' => $this->terminal->id, 'driver_id' => $driver->id,
            'vehicle_id' => $this->vehicle($driver)->id, 'trip_type' => 'IRIDE', 'status' => 'ASSIGNED',
        ]) : null;

        return Booking::create([
            'trip_id' => $trip?->id, 'passenger_id' => $passenger->id, 'trip_type' => 'IRIDE',
            'pickup_location' => new Point(14.07, 121.32, 4326), 'dropoff_location' => new Point(14.08, 121.33, 4326),
            'boarding_pin' => '1234', 'share_token' => Str::random(40), 'status' => $status,
        ]);
    }

    // --- Middleware -----------------------------------------------------------------------

    public function test_driver_approved_middleware_only_lets_approved_drivers_through(): void
    {
        $this->getJson('/api/test/driver-only')->assertUnauthorized();

        $this->actingAs($this->driver('APPROVED'), 'sanctum')->getJson('/api/test/driver-only')->assertOk();

        $this->actingAs($this->driver('SUBMITTED'), 'sanctum')->getJson('/api/test/driver-only')
            ->assertForbidden()->assertJsonPath('message', 'Your application is waiting for your TODA president to review it.');
        $this->actingAs($this->driver('SUSPENDED'), 'sanctum')->getJson('/api/test/driver-only')->assertForbidden();
        $this->actingAs($this->user(UserRole::PASSENGER), 'sanctum')->getJson('/api/test/driver-only')
            ->assertForbidden()->assertJsonPath('message', 'Only driver accounts can do this.');
    }

    public function test_role_middleware_returns_403_for_other_roles(): void
    {
        $this->actingAs($this->user(UserRole::PASSENGER), 'sanctum')->getJson('/api/test/passenger-only')->assertOk();
        $this->actingAs($this->driver('APPROVED'), 'sanctum')->getJson('/api/test/passenger-only')->assertForbidden();
    }

    // --- Policies -------------------------------------------------------------------------

    public function test_toda_policy(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $president = $this->user(UserRole::TODA_PRESIDENT, $this->toda->id);
        $member = $this->driver('APPROVED', $this->toda);
        $passenger = $this->user(UserRole::PASSENGER);

        $this->assertTrue(Gate::forUser($admin)->allows('update', $this->toda));
        $this->assertTrue(Gate::forUser($president)->allows('manage', $this->toda));
        $this->assertFalse(Gate::forUser($president)->allows('manage', $this->otherToda));
        $this->assertFalse(Gate::forUser($president)->allows('update', $this->toda), 'boundaries are admin-only');
        $this->assertTrue(Gate::forUser($member)->allows('view', $this->toda));
        $this->assertFalse(Gate::forUser($member)->allows('view', $this->otherToda));
        $this->assertFalse(Gate::forUser($passenger)->allows('viewAny', Toda::class));
    }

    public function test_terminal_policy(): void
    {
        $president = $this->user(UserRole::TODA_PRESIDENT, $this->toda->id);
        $outsider = $this->user(UserRole::TODA_PRESIDENT, $this->otherToda->id);
        $passenger = $this->user(UserRole::PASSENGER);

        $this->assertTrue(Gate::forUser($president)->allows('manageQueue', $this->terminal));
        $this->assertFalse(Gate::forUser($outsider)->allows('manageQueue', $this->terminal));
        $this->assertFalse(Gate::forUser($president)->allows('update', $this->terminal), 'geofences are admin-only');
        $this->assertTrue(Gate::forUser($passenger)->allows('view', $this->terminal));

        $this->terminal->update(['is_active' => false]);
        $this->assertFalse(Gate::forUser($passenger)->allows('view', $this->terminal));
        $this->assertTrue(Gate::forUser($president)->allows('view', $this->terminal));
    }

    public function test_driver_profile_policy_follows_the_vetting_pipeline(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $president = $this->user(UserRole::TODA_PRESIDENT, $this->toda->id);
        $outsider = $this->user(UserRole::TODA_PRESIDENT, $this->otherToda->id);
        $driver = $this->driver('SUBMITTED', $this->toda);
        $profile = $driver->driverProfile;

        $this->assertTrue(Gate::forUser($driver)->allows('view', $profile));
        $this->assertTrue(Gate::forUser($president)->allows('view', $profile));
        $this->assertFalse(Gate::forUser($outsider)->allows('view', $profile));
        $this->assertFalse(Gate::forUser($this->driver('APPROVED'))->allows('view', $profile), 'drivers cannot see each other');

        $this->assertTrue(Gate::forUser($president)->allows('vet', $profile));
        $this->assertFalse(Gate::forUser($outsider)->allows('vet', $profile));
        $this->assertFalse(Gate::forUser($admin)->allows('approve', $profile), 'admin approves only after TODA endorsement');
        $this->assertFalse(Gate::forUser($driver)->allows('update', $profile), 'submitted applications are locked');

        $profile->update(['verification_status' => 'ENDORSED_BY_TODA']);
        $this->assertTrue(Gate::forUser($admin)->allows('approve', $profile));
        $this->assertFalse(Gate::forUser($president)->allows('approve', $profile));

        $profile->update(['verification_status' => 'REJECTED']);
        $this->assertTrue(Gate::forUser($driver)->allows('update', $profile));
    }

    public function test_vehicle_policy(): void
    {
        $owner = $this->driver('APPROVED', $this->toda);
        $vehicle = $this->vehicle($owner);
        $president = $this->user(UserRole::TODA_PRESIDENT, $this->toda->id);
        $outsider = $this->user(UserRole::TODA_PRESIDENT, $this->otherToda->id);

        $this->assertTrue(Gate::forUser($owner)->allows('update', $vehicle));
        $this->assertTrue(Gate::forUser($president)->allows('view', $vehicle));
        $this->assertFalse(Gate::forUser($president)->allows('update', $vehicle));
        $this->assertFalse(Gate::forUser($outsider)->allows('view', $vehicle));
        $this->assertFalse(Gate::forUser($this->user(UserRole::PASSENGER))->allows('create', Vehicle::class));
    }

    public function test_booking_policy(): void
    {
        $passenger = $this->user(UserRole::PASSENGER);
        PassengerProfile::create(['user_id' => $passenger->id]);
        $driver = $this->driver('APPROVED', $this->toda);
        $booking = $this->booking($passenger, $driver, 'ACCEPTED');
        $otherPassenger = $this->user(UserRole::PASSENGER);

        $this->assertTrue(Gate::forUser($passenger)->allows('view', $booking));
        $this->assertTrue(Gate::forUser($driver)->allows('view', $booking));
        $this->assertTrue(Gate::forUser($this->user(UserRole::TODA_PRESIDENT, $this->toda->id))->allows('view', $booking));
        $this->assertFalse(Gate::forUser($otherPassenger)->allows('view', $booking));
        $this->assertFalse(Gate::forUser($this->driver('APPROVED'))->allows('view', $booking));

        $this->assertTrue(Gate::forUser($passenger)->allows('cancel', $booking));
        $this->assertTrue(Gate::forUser($driver)->allows('operate', $booking));
        $this->assertFalse(Gate::forUser($passenger)->allows('operate', $booking));

        $booking->update(['status' => 'COMPLETED']);
        $this->assertFalse(Gate::forUser($passenger)->allows('cancel', $booking));

        $this->assertTrue(Gate::forUser($passenger)->allows('create', Booking::class));
        $passenger->passengerProfile->update(['is_suspended' => true]);
        $this->assertFalse(Gate::forUser($passenger->fresh())->allows('create', Booking::class));
        $this->assertFalse(Gate::forUser($driver)->allows('create', Booking::class));
    }
}
