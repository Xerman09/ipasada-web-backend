<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\SystemActivityLog;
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

class TripExecutionTest extends TestCase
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
        $this->driver = $this->makeDriver();
    }

    private function makeDriver(): User
    {
        $d = User::create(['full_name' => 'Driver '.++$this->n, 'phone_number' => '+6390010000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'X'.$this->n, 'verification_status' => 'APPROVED']);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (700 + $this->n).'-TRP', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);

        return $d;
    }

    /** An ASSIGNED trip for $this->driver with $passengers accepted bookings (PINs 1111, 2222, ...). */
    private function trip(int $passengers = 1, string $type = 'IRIDE'): Trip
    {
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id,
            'vehicle_id' => $this->driver->vehicles()->value('id'), 'trip_type' => $type, 'status' => 'ASSIGNED']);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id, 'queue_position' => 1, 'status' => 'ON_TRIP']);
        $p = $this->terminal->location;
        foreach (range(1, $passengers) as $i) {
            $pax = User::create(['full_name' => 'Pax '.++$this->n, 'phone_number' => '+6390010000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
            Booking::create(['trip_id' => $trip->id, 'passenger_id' => $pax->id, 'trip_type' => $type,
                'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.02, $p->longitude, 4326),
                'calculated_fare' => 20 + $i, 'boarding_pin' => str_repeat((string) $i, 4), 'share_token' => Str::random(64), 'status' => 'ACCEPTED']);
        }

        return $trip;
    }

    private function asDriver(?User $driver = null): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($driver ?? $this->driver, 'sanctum');
    }

    public function test_full_trip_arrive_pin_dropoff_complete(): void
    {
        $trip = $this->trip();
        $booking = $trip->bookings()->first();

        $this->asDriver()->postJson("/api/v1/driver/trips/{$trip->id}/arrive")->assertOk()->assertJsonPath('trip_status', 'DRIVER_ARRIVED');
        $this->assertNotNull($booking->fresh()->driver_arrived_at);
        Event::assertDispatched(TripStatusChanged::class, fn ($e) => $e->event === 'DRIVER_ARRIVED'
            && $e->broadcastOn()[0]->name === "private-trip.{$trip->id}"
            && $e->broadcastWith()['wait']['seconds'] === 300
            && ! str_contains(json_encode($e->broadcastWith()), '1111'));

        $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => '1111'])->assertOk()->assertJsonPath('trip_status', 'IN_PROGRESS');
        $this->assertSame('BOARDED', $booking->fresh()->status);
        $this->assertNotNull($trip->fresh()->started_at);

        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff")->assertOk()->assertJsonPath('booking_status', 'COMPLETED')->assertJsonPath('passengers_remaining', 0);

        $this->postJson("/api/v1/driver/trips/{$trip->id}/complete")->assertOk()->assertJsonPath('gross_fare', 21)->assertJsonPath('passengers', 1);
        $this->assertSame('COMPLETED', $trip->fresh()->status);
        $this->assertNotNull($trip->fresh()->completed_at);
        $this->assertSame('OFFLINE', TerminalQueue::where('driver_id', $this->driver->id)->value('status'), 'the tricycle is released');
        $this->assertDatabaseHas('queue_logs', ['driver_id' => $this->driver->id, 'event' => 'TRIP_COMPLETED']);
        $this->assertSame(1, $this->driver->driverProfile->fresh()->total_trips);
    }

    public function test_wrong_pin_is_refused_with_the_checklist_message(): void
    {
        $trip = $this->trip();
        $booking = $trip->bookings()->first();

        $this->asDriver()->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => '9999'])
            ->assertStatus(422)->assertJsonPath('message', 'Invalid Boarding PIN. Boarding denied.');
        $this->assertSame('ACCEPTED', $booking->fresh()->status);
        $this->assertSame('ASSIGNED', $trip->fresh()->status);

        $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", [])->assertStatus(422)->assertJsonValidationErrors('boarding_pin');
    }

    public function test_pin_guessing_is_locked_after_five_wrong_tries(): void
    {
        $booking = $this->trip()->bookings()->first();
        $this->asDriver();

        foreach (['0000', '0001', '0002', '0003', '0004'] as $guess) {
            $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => $guess])->assertStatus(422);
        }
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => '1111'])->assertStatus(429)->assertJsonPath('reason', 'PIN_LOCKED');
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'boarding_pin_locked', 'model_id' => $booking->id]);

        $this->travel(16)->minutes();
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => '1111'])->assertOk();
    }

    public function test_pooled_trip_needs_the_booking_for_arrival_and_every_dropoff_before_completing(): void
    {
        $trip = $this->trip(2, 'WERIDE');
        [$b1, $b2] = $trip->bookings()->orderBy('boarding_pin')->get()->all();
        $this->asDriver();

        $this->postJson("/api/v1/driver/trips/{$trip->id}/arrive")->assertStatus(422);
        $this->postJson("/api/v1/driver/trips/{$trip->id}/arrive", ['booking_id' => $b1->id])->assertOk();
        $this->postJson("/api/v1/driver/bookings/{$b1->id}/pickup", ['boarding_pin' => '1111'])->assertOk();

        // The second passenger's arrival keeps the trip IN_PROGRESS.
        $this->postJson("/api/v1/driver/trips/{$trip->id}/arrive", ['booking_id' => $b2->id])->assertOk()->assertJsonPath('trip_status', 'IN_PROGRESS');
        $this->postJson("/api/v1/driver/bookings/{$b2->id}/pickup", ['boarding_pin' => '2222'])->assertOk();
        $this->postJson("/api/v1/driver/bookings/{$b1->id}/dropoff")->assertOk()->assertJsonPath('passengers_remaining', 1);

        $this->postJson("/api/v1/driver/trips/{$trip->id}/complete")->assertStatus(409)->assertJsonPath('message', 'Drop off every passenger first (1 still on this trip).');
        $this->postJson("/api/v1/driver/bookings/{$b2->id}/dropoff")->assertOk();
        $this->postJson("/api/v1/driver/trips/{$trip->id}/complete")->assertOk()->assertJsonPath('gross_fare', 43)->assertJsonPath('passengers', 2);
    }

    public function test_steps_must_happen_in_order(): void
    {
        $trip = $this->trip();
        $booking = $trip->bookings()->first();
        $this->asDriver();

        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff")->assertStatus(409);
        $this->postJson("/api/v1/driver/trips/{$trip->id}/complete")->assertStatus(409);
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => '1111'])->assertOk();
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => '1111'])->assertStatus(409)->assertJsonPath('message', 'This passenger is already on board.');
        $this->postJson("/api/v1/driver/trips/{$trip->id}/arrive")->assertStatus(409);
    }

    public function test_other_drivers_cannot_touch_the_trip(): void
    {
        $trip = $this->trip();
        $booking = $trip->bookings()->first();
        $other = $this->makeDriver();

        $this->asDriver($other)->postJson("/api/v1/driver/trips/{$trip->id}/arrive")->assertNotFound();
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => '1111'])->assertNotFound();
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff")->assertNotFound();
        $this->postJson("/api/v1/driver/trips/{$trip->id}/complete")->assertNotFound();
        $this->assertSame('ACCEPTED', $booking->fresh()->status);

        $passenger = $booking->passenger;
        $this->app['auth']->forgetGuards();
        $this->actingAs($passenger, 'sanctum')->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => '1111'])->assertForbidden();
    }

    /** Phase 40.1: steps saved on the phone without signal keep the time of the tap. */
    public function test_steps_sent_late_keep_the_time_they_happened(): void
    {
        $this->travelTo(now()->startOfMinute());
        $trip = $this->trip();
        $booking = $trip->bookings()->first();
        $this->asDriver()->postJson("/api/v1/driver/trips/{$trip->id}/arrive", ['happened_at' => now()->subMinutes(40)->toIso8601String()])->assertOk();
        $this->assertTrue($booking->fresh()->driver_arrived_at->equalTo(now()), 'arrival always uses the server time: the passenger wait starts when they can be told');

        $this->travel(30)->minutes();
        $boarded = now()->subMinutes(25);
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => '1111', 'happened_at' => $boarded->toIso8601String()])->assertOk();
        $this->assertTrue($booking->fresh()->boarded_at->equalTo($boarded));
        $this->assertTrue($trip->fresh()->started_at->equalTo($boarded));

        $dropped = now()->subMinutes(10);
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff", ['happened_at' => $dropped->toIso8601String()])->assertOk();
        $this->assertTrue($booking->fresh()->dropped_off_at->equalTo($dropped));

        // Before the last drop-off cannot be right: the drop-off time is used instead.
        $this->postJson("/api/v1/driver/trips/{$trip->id}/complete", ['happened_at' => now()->subMinutes(20)->toIso8601String()])->assertOk();
        $this->assertTrue($trip->fresh()->completed_at->equalTo($dropped));

        $logged = SystemActivityLog::where('action', 'trip_step_sent_late')->get();
        $this->assertSame(['boarded', 'dropped_off', 'trip_completed'], $logged->pluck('new_values.step')->all());
        $this->assertSame(600, $logged[1]->new_values['delay_seconds']);
    }

    public function test_an_unbelievable_phone_time_is_ignored(): void
    {
        $this->travelTo(now()->startOfMinute());
        $trip = $this->trip();
        $booking = $trip->bookings()->first();
        $this->asDriver()->postJson("/api/v1/driver/trips/{$trip->id}/arrive")->assertOk();

        $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => '1111', 'happened_at' => now()->addHour()->toIso8601String()])->assertOk();
        $this->assertTrue($booking->fresh()->boarded_at->equalTo(now()), 'a time in the future');

        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff", ['happened_at' => now()->subHours(5)->toIso8601String()])->assertOk();
        $this->assertTrue($booking->fresh()->dropped_off_at->equalTo(now()), 'more than 3 hours old');

        $this->postJson("/api/v1/driver/trips/{$trip->id}/complete", ['happened_at' => 'not a date'])->assertStatus(422);
        $this->assertSame(0, SystemActivityLog::where('action', 'trip_step_sent_late')->count());
    }
}
