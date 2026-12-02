<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\BookingDispatchUpdated;
use App\Events\DispatchOfferSent;
use App\Events\TerminalQueueUpdated;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\PassengerProfile;
use App\Models\RecurringRide;
use App\Models\ScheduledRide;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\ScheduledRideService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Phase 20: rides booked ahead, repeat rides, drivers accepting in advance, reminders and dispatch. */
class ScheduledRidesTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    private User $passenger;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila')); // a Tuesday
        Event::fake([DispatchOfferSent::class, TerminalQueueUpdated::class, BookingDispatchUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $this->passenger = User::create(['full_name' => 'Ana Reyes', 'first_name' => 'Ana', 'phone_number' => '+639009100001', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $this->passenger->id, 'kyc_tier' => 'TIER_2_VERIFIED']);
    }

    private function driver(?int $queuePosition = null): User
    {
        $d = User::create(['full_name' => 'Driver '.++$this->n.' Cruz', 'phone_number' => '+6390091000'.str_pad((string) (10 + $this->n), 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'SR'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => '0'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (300 + $this->n).'-SCH', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);
        if ($queuePosition) {
            TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => $queuePosition, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);
        }

        return $d;
    }

    private function trip(array $over = []): array
    {
        $t = $this->terminal->location;

        return $over + [
            'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude, 'pickup_address' => 'Blue gate, Rizal St.',
            'dropoff_latitude' => $t->latitude + 0.008, 'dropoff_longitude' => $t->longitude, 'dropoff_address' => 'Public market',
        ];
    }

    private function bookAt(string $when)
    {
        return $this->actingAs($this->passenger, 'sanctum')->postJson('/api/v1/passenger/scheduled-rides', $this->trip(['pickup_at' => Carbon::parse($when, 'Asia/Manila')->toIso8601String()]));
    }

    public function test_a_verified_passenger_books_ahead_within_the_window(): void
    {
        $this->bookAt('2026-01-27 14:10')->assertUnprocessable()->assertJsonValidationErrors('pickup_at'); // too soon
        $this->bookAt('2026-02-05 08:00')->assertUnprocessable(); // more than 7 days
        $this->actingAs($this->passenger, 'sanctum')->postJson('/api/v1/passenger/scheduled-rides', $this->trip(['pickup_latitude' => 14.9, 'pickup_at' => now()->addDay()->toIso8601String()]))
            ->assertUnprocessable()->assertJsonValidationErrors('pickup_latitude'); // outside every TODA

        $id = $this->bookAt('2026-01-28 06:30')->assertCreated()->assertJsonPath('ride.status', 'SCHEDULED')->json('ride.id');
        $ride = ScheduledRide::findOrFail($id);
        $this->assertSame($this->terminal->toda_id, $ride->toda_id);
        $this->assertGreaterThan(0, $ride->estimated_fare);
        $this->getJson('/api/v1/passenger/scheduled-rides')->assertOk()->assertJsonPath('rides.0.id', $id)->assertJsonPath('rides.0.pickup.address', 'Blue gate, Rizal St.');

        // Not verified: refused.
        $this->passenger->passengerProfile->update(['kyc_tier' => 'TIER_1_BASIC']);
        $this->bookAt('2026-01-28 09:00')->assertUnprocessable()->assertJsonPath('errors.pickup_at.0', 'Verify your identity first (Account → My information). Booking ahead is for verified passengers.');

        // Cancelling.
        $this->postJson("/api/v1/passenger/scheduled-rides/{$id}/cancel")->assertOk();
        $this->assertSame('CANCELLED', $ride->fresh()->status);
    }

    public function test_a_driver_accepts_in_advance_and_gets_the_ride_at_pickup_time(): void
    {
        $id = $this->bookAt('2026-01-28 06:30')->json('ride.id');
        $pedro = $this->driver();
        $other = $this->driver();

        $this->app['auth']->forgetGuards();
        $this->actingAs($pedro, 'sanctum')->getJson('/api/v1/driver/scheduled-rides')->assertOk()->assertJsonPath('0.id', $id)->assertJsonPath('0.passenger.first_name', 'Ana')->assertJsonMissingPath('0.passenger.phone_number');
        $this->postJson("/api/v1/driver/scheduled-rides/{$id}/accept")->assertOk();
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->passenger->id, 'title' => 'Your booked ride has a driver']);

        // A second driver cannot take it, and it leaves their list.
        $this->app['auth']->forgetGuards();
        $this->actingAs($other, 'sanctum')->postJson("/api/v1/driver/scheduled-rides/{$id}/accept")->assertStatus(409);
        $this->getJson('/api/v1/driver/scheduled-rides')->assertJsonCount(0);

        // 30 minutes before: reminders. 10 minutes before: an accepted booking for Pedro.
        $this->travelTo(Carbon::parse('2026-01-28 06:00', 'Asia/Manila'));
        $this->assertSame(1, app(ScheduledRideService::class)->tick()['reminded']);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->passenger->id, 'title' => 'Your ride is soon']);
        $this->travelTo(Carbon::parse('2026-01-28 06:21', 'Asia/Manila'));
        $this->assertSame(1, app(ScheduledRideService::class)->tick()['dispatched']);

        $ride = ScheduledRide::findOrFail($id);
        $booking = Booking::findOrFail($ride->booking_id);
        $this->assertSame(['DISPATCHED', 'ACCEPTED', $pedro->id, $id], [$ride->status, $booking->status, $booking->trip->driver_id, $booking->scheduled_ride_id]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($pedro, 'sanctum')->getJson('/api/v1/driver/trips/current')->assertJsonPath('trip.bookings.0.id', $booking->id);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->passenger, 'sanctum')->getJson("/api/v1/passenger/bookings/{$booking->id}")->assertOk()->assertJsonPath('booking.status', 'ACCEPTED');
    }

    public function test_without_an_accepted_driver_it_goes_to_the_line_or_is_missed(): void
    {
        $id = $this->bookAt('2026-01-28 06:30')->json('ride.id');

        // Nobody in line at 6:20: it keeps trying until 6:40, then it is missed.
        $this->travelTo(Carbon::parse('2026-01-28 06:20', 'Asia/Manila'));
        $this->assertSame(0, app(ScheduledRideService::class)->tick()['dispatched']);
        $this->assertSame('SCHEDULED', ScheduledRide::find($id)->status);
        $this->travelTo(Carbon::parse('2026-01-28 06:41', 'Asia/Manila'));
        $this->assertSame(1, app(ScheduledRideService::class)->tick()['missed']);
        $this->assertSame('MISSED', ScheduledRide::find($id)->status);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->passenger->id, 'title' => 'Sorry, no tricycle for your booked ride']);

        // Another booked ride with a driver waiting in line: offered like any iRide.
        $this->travelTo(Carbon::parse('2026-01-28 07:00', 'Asia/Manila'));
        $second = $this->bookAt('2026-01-28 08:00')->json('ride.id');
        $juan = $this->driver(1);
        $this->travelTo(Carbon::parse('2026-01-28 07:51', 'Asia/Manila'));
        $this->assertSame(1, app(ScheduledRideService::class)->tick()['dispatched']);
        $booking = Booking::findOrFail(ScheduledRide::find($second)->booking_id);
        $this->assertSame('PENDING', $booking->status);
        $this->assertSame($juan->id, DispatchLog::where('booking_id', $booking->id)->value('driver_id'));
    }

    public function test_repeat_rides_book_the_next_days_and_can_be_stopped(): void
    {
        $this->actingAs($this->passenger, 'sanctum')->postJson('/api/v1/passenger/recurring-rides', $this->trip(['days' => [1, 2, 3, 4, 5], 'pickup_time' => '06:30']))
            ->assertCreated()->assertJsonPath('repeat.days_label', 'Weekdays');
        // Tuesday 2 PM: today's 6:30 has passed, so Wednesday and Thursday are booked.
        $this->assertSame(['2026-01-28 06:30', '2026-01-29 06:30'], ScheduledRide::orderBy('pickup_at')->get()->map(fn ($r) => $r->pickup_at->format('Y-m-d H:i'))->all());

        // Running again makes no duplicates; on Thursday, Friday is added (the weekend is skipped).
        $this->assertSame(0, app(ScheduledRideService::class)->tick()['generated']);
        $this->travelTo(Carbon::parse('2026-01-29 07:00', 'Asia/Manila'));
        ScheduledRide::where('pickup_at', '<', now())->update(['status' => 'DISPATCHED']);
        app(ScheduledRideService::class)->tick();
        $this->assertSame(['2026-01-30 06:30'], ScheduledRide::where('status', 'SCHEDULED')->get()->map(fn ($r) => $r->pickup_at->format('Y-m-d H:i'))->all());

        $rule = RecurringRide::sole();
        $this->getJson('/api/v1/passenger/scheduled-rides')->assertJsonPath('repeats.0.id', $rule->id);
        $this->deleteJson("/api/v1/passenger/recurring-rides/{$rule->id}")->assertOk();
        $this->assertSame(0, ScheduledRide::where('status', 'SCHEDULED')->count());
        $this->assertFalse($rule->fresh()->is_active);
    }

    public function test_a_driver_can_release_and_cannot_hold_two_rides_at_once(): void
    {
        $first = $this->bookAt('2026-01-28 06:30')->json('ride.id');
        $close = $this->bookAt('2026-01-28 06:50')->json('ride.id');
        $pedro = $this->driver();

        $this->app['auth']->forgetGuards();
        $this->actingAs($pedro, 'sanctum')->postJson("/api/v1/driver/scheduled-rides/{$first}/accept")->assertOk();
        $this->postJson("/api/v1/driver/scheduled-rides/{$close}/accept")->assertStatus(409)->assertJsonPath('message', 'You already accepted a ride close to this time.');
        $this->postJson("/api/v1/driver/scheduled-rides/{$first}/release")->assertOk();
        $this->assertNull(ScheduledRide::find($first)->driver_id);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->passenger->id, 'title' => 'Finding another driver']);
    }
}
