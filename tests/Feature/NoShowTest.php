<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\PassengerProfile;
use App\Models\Payment;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

class NoShowTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TripStatusChanged::class, TerminalQueueUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $this->driver = $this->user(UserRole::DRIVER);
        DriverProfile::create(['user_id' => $this->driver->id, 'license_number' => 'NS1', 'verification_status' => 'APPROVED']);
        Vehicle::create(['driver_id' => $this->driver->id, 'plate_number' => '321-NSW', 'mtop_number' => 'M', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C', 'engine_number' => 'E']);
    }

    private function user(UserRole $role): User
    {
        return User::create(['full_name' => $role->value.' '.++$this->n, 'phone_number' => '+6390020000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role]);
    }

    /** Pickup 400 m north of the terminal. The driver arrived $arrivedSecondsAgo seconds ago. */
    private function pickupPoint(float $extraNorth = 0): Point
    {
        $t = $this->terminal->location;

        return new Point($t->latitude + (400 + $extraNorth) / 111_195, $t->longitude, 4326);
    }

    private function trip(int $arrivedSecondsAgo = 301, int $strikes = 0, int $otherPassengers = 0): Booking
    {
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id,
            'vehicle_id' => $this->driver->vehicles()->value('id'), 'trip_type' => $otherPassengers ? 'WERIDE' : 'IRIDE', 'status' => 'DRIVER_ARRIVED']);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id, 'queue_position' => 1, 'status' => 'ON_TRIP']);

        $make = function (string $status, ?int $arrived) use ($trip) {
            $pax = $this->user(UserRole::PASSENGER);

            return Booking::create(['trip_id' => $trip->id, 'passenger_id' => $pax->id, 'trip_type' => $trip->trip_type,
                'pickup_location' => $this->pickupPoint(), 'dropoff_location' => $this->pickupPoint(2000), 'calculated_fare' => 22,
                'boarding_pin' => '4321', 'share_token' => Str::random(64), 'status' => $status,
                'driver_arrived_at' => $arrived === null ? null : now()->subSeconds($arrived)]);
        };

        $booking = $make('ACCEPTED', $arrivedSecondsAgo);
        PassengerProfile::create(['user_id' => $booking->passenger_id, 'no_show_strike_count' => $strikes, 'unpaid_penalty_balance' => 10]);
        Payment::create(['booking_id' => $booking->id, 'passenger_id' => $booking->passenger_id, 'amount' => 22, 'payment_method' => 'CASH', 'status' => 'PENDING']);
        for ($i = 0; $i < $otherPassengers; $i++) {
            $make('BOARDED', 900);
        }

        return $booking;
    }

    private function queueDriver(int $position): User
    {
        $d = $this->user(UserRole::DRIVER);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => $position, 'status' => 'WAITING']);

        return $d;
    }

    private function noShow(Booking $booking, float $metresFromPickup = 10, bool $mock = false)
    {
        $here = $this->pickupPoint($metresFromPickup);
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->driver, 'sanctum')->postJson("/api/v1/driver/bookings/{$booking->id}/no-show", [
            'latitude' => $here->latitude, 'longitude' => $here->longitude, 'is_mock_gps' => $mock,
        ]);
    }

    public function test_no_show_charges_the_passenger_and_gives_the_driver_back_first_place(): void
    {
        $booking = $this->trip();
        $nowFirst = $this->queueDriver(1);
        $second = $this->queueDriver(2);

        $this->noShow($booking)->assertOk()
            ->assertJsonPath('booking_status', 'NO_SHOW')->assertJsonPath('passenger_penalty', 25)->assertJsonPath('queue_restored', true);

        $this->assertSame('NO_SHOW', $booking->fresh()->status);
        $this->assertSame('FAILED', $booking->payments()->value('status'));
        $profile = PassengerProfile::where('user_id', $booking->passenger_id)->first();
        $this->assertEquals(35.00, $profile->unpaid_penalty_balance);   // 10.00 already owed + 25.00
        $this->assertSame(1, $profile->no_show_strike_count);
        $this->assertFalse($profile->is_suspended);

        $this->assertSame('CANCELLED', $booking->trip->fresh()->status);
        $mine = TerminalQueue::where('driver_id', $this->driver->id)->first();
        $this->assertSame(['WAITING', 1], [$mine->status, $mine->queue_position]);
        $this->assertSame([2, 3], [TerminalQueue::where('driver_id', $nowFirst->id)->value('queue_position'), TerminalQueue::where('driver_id', $second->id)->value('queue_position')]);
        $this->assertDatabaseHas('queue_logs', ['driver_id' => $this->driver->id, 'event' => 'NO_SHOW_PROTECTED']);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'booking_no_show', 'model_id' => $booking->id]);
        Event::assertDispatched(TripStatusChanged::class, fn ($e) => $e->event === 'PASSENGER_NO_SHOW');
    }

    public function test_the_third_strike_suspends_the_passenger(): void
    {
        $booking = $this->trip(strikes: 2);

        $this->noShow($booking)->assertOk();

        $profile = PassengerProfile::where('user_id', $booking->passenger_id)->first();
        $this->assertSame(3, $profile->no_show_strike_count);
        $this->assertTrue($profile->is_suspended);
    }

    public function test_the_driver_must_wait_five_minutes_after_arriving(): void
    {
        $this->freezeTime();
        $booking = $this->trip(arrivedSecondsAgo: 240);
        $this->noShow($booking)->assertStatus(422)->assertJsonPath('message', 'Wait 1:00 more before marking a no-show.');

        $notArrived = $this->trip(arrivedSecondsAgo: 301);
        $notArrived->update(['driver_arrived_at' => null]);
        $this->noShow($notArrived)->assertStatus(422);

        $this->travel(61)->seconds();
        $this->noShow($booking)->assertOk();
    }

    public function test_the_driver_must_be_within_50_metres_of_the_pickup(): void
    {
        $booking = $this->trip();

        $this->noShow($booking, metresFromPickup: 80)->assertStatus(422)->assertJsonPath('message', 'You are 80 m from the pickup point. Be within 50 m to mark a no-show.');
        $this->noShow($booking, metresFromPickup: 45)->assertOk();
    }

    public function test_mock_gps_is_refused_and_logged(): void
    {
        $booking = $this->trip();

        $this->noShow($booking, mock: true)->assertStatus(422);
        $this->assertSame('ACCEPTED', $booking->fresh()->status);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'no_show_mock_gps_blocked']);
    }

    public function test_a_pooled_trip_carries_on_without_a_queue_change(): void
    {
        $booking = $this->trip(otherPassengers: 1);

        $this->noShow($booking)->assertOk()->assertJsonPath('queue_restored', false);

        $this->assertSame('DRIVER_ARRIVED', $booking->trip->fresh()->status, 'the other passenger is still riding');
        $this->assertSame('ON_TRIP', TerminalQueue::where('driver_id', $this->driver->id)->value('status'));
    }

    public function test_only_the_trips_driver_and_only_before_boarding(): void
    {
        $booking = $this->trip();
        $other = $this->user(UserRole::DRIVER);
        DriverProfile::create(['user_id' => $other->id, 'license_number' => 'NS2', 'verification_status' => 'APPROVED']);
        $here = $this->pickupPoint();

        $this->actingAs($other, 'sanctum')->postJson("/api/v1/driver/bookings/{$booking->id}/no-show", ['latitude' => $here->latitude, 'longitude' => $here->longitude, 'is_mock_gps' => false])
            ->assertNotFound();

        $booking->update(['status' => 'BOARDED']);
        $this->noShow($booking)->assertStatus(409);
    }
}
