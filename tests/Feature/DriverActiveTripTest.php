<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Task 9.6: GET /driver/trips/current, which the rider app's active-trip screen runs on. */
class DriverActiveTripTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TripStatusChanged::class, TerminalQueueUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
    }

    private function driver(): User
    {
        $d = User::create(['full_name' => 'Driver '.++$this->n, 'phone_number' => '+6390020000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'AT'.$this->n, 'verification_status' => 'APPROVED']);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (800 + $this->n).'-ACT', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);

        return $d;
    }

    private function trip(User $driver, array $statuses, string $tripStatus = 'ASSIGNED'): Trip
    {
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $driver->id,
            'vehicle_id' => $driver->vehicles()->value('id'), 'trip_type' => count($statuses) > 1 ? 'WERIDE' : 'IRIDE', 'status' => $tripStatus]);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $driver->id, 'queue_position' => 1, 'status' => 'ON_TRIP']);
        $p = $this->terminal->location;
        foreach ($statuses as $i => $status) {
            $pax = User::create(['full_name' => 'Ana Pax'.++$this->n, 'phone_number' => '+6390020000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
            Booking::create(['trip_id' => $trip->id, 'passenger_id' => $pax->id, 'trip_type' => $trip->trip_type,
                'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.02, $p->longitude, 4326),
                'pickup_address' => 'Stop '.$i, 'calculated_fare' => 25, 'boarding_pin' => '4321', 'share_token' => Str::random(64), 'status' => $status]);
        }

        return $trip;
    }

    public function test_no_trip_returns_null(): void
    {
        $this->actingAs($this->driver(), 'sanctum')->getJson('/api/v1/driver/trips/current')->assertOk()->assertExactJson(['trip' => null]);
    }

    public function test_current_trip_lists_open_stops_and_the_wait_after_arrival(): void
    {
        $driver = $this->driver();
        $trip = $this->trip($driver, ['ACCEPTED', 'CANCELLED']);

        $res = $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/trips/current')->assertOk()
            ->assertJsonPath('trip.id', $trip->id)
            ->assertJsonPath('trip.status', 'ASSIGNED')
            ->assertJsonPath('trip.terminal.name', $this->terminal->name)
            ->assertJsonCount(1, 'trip.bookings')   // the cancelled passenger is left out
            ->assertJsonPath('trip.bookings.0.passenger.name', 'Ana')
            ->assertJsonPath('trip.bookings.0.pickup.address', 'Stop 0')
            ->assertJsonPath('trip.bookings.0.wait_ends_at', null);
        $this->assertArrayNotHasKey('boarding_pin', $res->json('trip.bookings.0'));

        $this->actingAs($driver, 'sanctum')->postJson("/api/v1/driver/trips/{$trip->id}/arrive")->assertOk();

        $booking = $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/trips/current')->assertJsonPath('trip.status', 'DRIVER_ARRIVED')->json('trip.bookings.0');
        $this->assertNotNull($booking['driver_arrived_at']);
        $this->assertSame(300, (int) round(Carbon::parse($booking['driver_arrived_at'])->diffInSeconds(Carbon::parse($booking['wait_ends_at']))));
    }

    public function test_finished_trips_and_other_drivers_trips_are_not_current(): void
    {
        $driver = $this->driver();
        $this->trip($driver, ['COMPLETED'], 'COMPLETED');
        $other = $this->driver();
        $this->trip($other, ['ACCEPTED']);

        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/trips/current')->assertOk()->assertExactJson(['trip' => null]);
    }
}
