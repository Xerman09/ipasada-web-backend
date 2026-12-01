<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\LostItem;
use App\Models\Terminal;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Phase 16: the rider app's lost items, "I found something" and language setting. */
class DriverAccountExtrasTest extends TestCase
{
    use RefreshDatabase;

    private User $driver;

    private Terminal $terminal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $this->driver = User::factory()->role(UserRole::DRIVER)->create();
    }

    private function ride(User $passenger): Booking
    {
        $vehicle = Vehicle::create(['driver_id' => $this->driver->id, 'plate_number' => 'P-'.Str::random(5), 'mtop_number' => 'M'.Str::random(5),
            'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.Str::random(6), 'engine_number' => 'E'.Str::random(6)]);
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id, 'vehicle_id' => $vehicle->id,
            'trip_type' => 'IRIDE', 'status' => 'COMPLETED', 'started_at' => now(), 'completed_at' => now()]);
        $p = $this->terminal->location;

        return Booking::create(['trip_id' => $trip->id, 'passenger_id' => $passenger->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326),
            'dropoff_address' => 'Public market', 'calculated_fare' => 20, 'boarding_pin' => '1111', 'share_token' => Str::random(64)]);
    }

    public function test_found_items_and_passenger_reports_show_without_the_passenger(): void
    {
        $passenger = User::factory()->role(UserRole::PASSENGER)->create(['full_name' => 'Juana Dela Cruz']);
        $ride = $this->ride($passenger);

        // "I found something": a driver's lost-item request on their own ride.
        $this->actingAs($this->driver, 'sanctum')->postJson('/api/v1/me/support-tickets', ['category' => 'LOST_ITEM', 'booking_id' => $ride->id, 'message' => 'Asul na payong sa upuan.'])->assertCreated();
        LostItem::create(['passenger_id' => $passenger->id, 'booking_id' => $ride->id, 'driver_id' => $this->driver->id, 'description' => 'Itim na wallet']);
        LostItem::create(['passenger_id' => $passenger->id, 'description' => 'Another driver’s ride', 'driver_id' => User::factory()->role(UserRole::DRIVER)->create()->id]);

        $res = $this->getJson('/api/v1/driver/lost-items')->assertOk()->assertJsonCount(2);
        $mine = collect($res->json())->keyBy('description');
        $this->assertTrue($mine['Asul na payong sa upuan.']['reported_by_me']);
        $this->assertSame('FOUND', $mine['Asul na payong sa upuan.']['status']);
        $this->assertFalse($mine['Itim na wallet']['reported_by_me']);
        $this->assertSame('Public market', $mine['Itim na wallet']['ride']['dropoff']);
        $this->assertStringNotContainsString('Juana', $res->getContent());

        // The passenger was told, and it is in their inbox.
        $this->actingAs($passenger, 'sanctum')->getJson('/api/v1/me/notifications')->assertJsonPath('data.0.title', 'Did you leave something?');
        $this->getJson('/api/v1/driver/lost-items')->assertForbidden();
    }

    public function test_the_driver_chooses_the_app_language(): void
    {
        $this->actingAs($this->driver, 'sanctum')->getJson('/api/v1/driver/preferences')->assertOk()->assertJson(['locale' => 'en']);
        $this->patchJson('/api/v1/driver/preferences', ['locale' => 'fil'])->assertOk()->assertJson(['locale' => 'fil']);
        $this->assertSame('fil', $this->driver->fresh()->locale);
        $this->patchJson('/api/v1/driver/preferences', ['locale' => 'es'])->assertUnprocessable();
    }
}
