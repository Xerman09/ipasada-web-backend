<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\SosStatusChanged;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\RatingFeedback;
use App\Models\Terminal;
use App\Models\Trip;
use App\Models\TripLocationTrack;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\SmsService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Mockery;
use Tests\TestCase;

/** Task 9.4: the passenger's live trip view, share link, in-trip SOS and rating. */
class PassengerTripTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([SosStatusChanged::class]);
        config(['services.tracking.base_url' => 'https://itrike.ph/track']);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();

        $sms = Mockery::mock(SmsService::class);
        $sms->shouldReceive('send')->andReturn(true);
        $this->app->instance(SmsService::class, $sms);

        $this->driver = $this->user(UserRole::DRIVER, 'Ramon Dizon');
        DriverProfile::create(['user_id' => $this->driver->id, 'license_number' => 'PT1', 'verification_status' => 'APPROVED', 'rating_avg' => 4.0]);
        DriverTodaMembership::create(['driver_id' => $this->driver->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'P-07', 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $this->driver->id, 'plate_number' => '707-PTV', 'make_model' => 'Honda TMX 155', 'mtop_number' => 'M1', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C1', 'engine_number' => 'E1']);
    }

    private function user(UserRole $role, string $name): User
    {
        return User::create(['full_name' => $name, 'phone_number' => '+6390080000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role]);
    }

    /** A pooled trip with one booking per entry: [passenger, status, dropoff degrees north]. */
    private function trip(array $riders): Trip
    {
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id,
            'vehicle_id' => $this->driver->vehicles()->value('id'), 'trip_type' => 'WERIDE', 'status' => 'IN_PROGRESS', 'started_at' => now()]);
        $t = $this->terminal->location;
        foreach ($riders as [$pax, $status, $north]) {
            Booking::create(['trip_id' => $trip->id, 'passenger_id' => $pax->id, 'trip_type' => 'WERIDE', 'status' => $status,
                'pickup_location' => new Point($t->latitude, $t->longitude, 4326), 'dropoff_location' => new Point($t->latitude + $north, $t->longitude, 4326),
                'dropoff_address' => "Stop {$north}", 'calculated_fare' => 15, 'boarding_pin' => '1234', 'share_token' => Str::random(64),
                'boarded_at' => $status === 'ACCEPTED' ? null : now()->subMinutes(5), 'dropped_off_at' => $status === 'COMPLETED' ? now()->subMinute() : null]);
        }

        return $trip;
    }

    public function test_passenger_sees_driver_live_location_and_stop_order_without_other_peoples_details(): void
    {
        [$ana, $ben] = [$this->user(UserRole::PASSENGER, 'Ana Reyes'), $this->user(UserRole::PASSENGER, 'Ben Cruz')];
        $trip = $this->trip([[$ana, 'BOARDED', 0.02], [$ben, 'BOARDED', 0.01]]);
        TripLocationTrack::create(['trip_id' => $trip->id, 'driver_id' => $this->driver->id, 'location' => new Point(14.071, 121.3253, 4326), 'recorded_at' => now()]);
        $booking = Booking::where('passenger_id', $ana->id)->first();

        $res = $this->actingAs($ana, 'sanctum')->getJson("/api/v1/passenger/bookings/{$booking->id}")->assertOk()
            ->assertJsonPath('booking.share_url', 'https://itrike.ph/track/'.$booking->share_token)
            ->assertJsonPath('trip.driver.first_name', 'Ramon')
            ->assertJsonPath('trip.driver.body_number', 'P-07')
            ->assertJsonPath('trip.driver.plate_number', '707-PTV')
            ->assertJsonPath('trip.driver_location.latitude', 14.071)
            // Phase 36.4: Ana is on board, so the estimate is to her drop-off: about 2.1 km at the
            // starting 14 km/h (no past rides yet) is 9 minutes.
            ->assertJsonPath('trip.eta', ['kind' => 'DROPOFF', 'minutes' => 9]);

        // Both picked up; Ben's drop-off (nearer) comes before Ana's.
        $stops = $res->json('trip.stops');
        $this->assertSame(['PICKUP', 'PICKUP', 'DROPOFF', 'DROPOFF'], array_column($stops, 'kind'));
        $this->assertSame([false, true], [$stops[2]['mine'], $stops[3]['mine']]);
        $this->assertNull($stops[2]['location'], 'another passenger\'s drop-off is not shown');
        $this->assertSame('Stop 0.02', $stops[3]['location']['address']);
        $this->assertStringNotContainsString('Ben', $res->getContent());
    }

    public function test_in_trip_sos_uses_the_trip_and_outsiders_are_refused(): void
    {
        $ana = $this->user(UserRole::PASSENGER, 'Ana Reyes');
        $trip = $this->trip([[$ana, 'BOARDED', 0.02]]);

        $this->actingAs($ana, 'sanctum')->postJson("/api/v1/trips/{$trip->id}/sos", ['latitude' => 14.07, 'longitude' => 121.32])
            ->assertCreated()->assertJsonPath('trip_id', $trip->id)->assertJsonPath('status', 'TRIGGERED');

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user(UserRole::PASSENGER, 'Stranger'), 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/sos", ['latitude' => 14.07, 'longitude' => 121.32])->assertForbidden();
    }

    public function test_rating_after_dropoff_updates_the_driver_average_once(): void
    {
        $ana = $this->user(UserRole::PASSENGER, 'Ana Reyes');
        $this->trip([[$ana, 'COMPLETED', 0.02]]);
        $booking = Booking::where('passenger_id', $ana->id)->first();
        RatingFeedback::create(['booking_id' => Booking::create([...$booking->only(['trip_id', 'trip_type', 'pickup_location', 'dropoff_location', 'calculated_fare', 'boarding_pin']),
            'passenger_id' => $this->user(UserRole::PASSENGER, 'Earlier')->id, 'status' => 'COMPLETED', 'share_token' => Str::random(64)])->id,
            'passenger_id' => $ana->id, 'driver_id' => $this->driver->id, 'rating' => 3]);

        $this->actingAs($ana, 'sanctum')->postJson("/api/v1/passenger/bookings/{$booking->id}/rating", ['rating' => 5, 'feedback' => '  Safe and polite.  '])
            ->assertCreated();
        $this->assertDatabaseHas('ratings_feedback', ['booking_id' => $booking->id, 'rating' => 5, 'feedback_text' => 'Safe and polite.', 'driver_id' => $this->driver->id]);
        $this->assertSame('4.00', $this->driver->driverProfile->fresh()->rating_avg, '(3 + 5) / 2');
        $this->getJson("/api/v1/passenger/bookings/{$booking->id}")->assertJsonPath('booking.rating', 5);

        $this->postJson("/api/v1/passenger/bookings/{$booking->id}/rating", ['rating' => 1])->assertStatus(409);
    }

    public function test_ride_history_lists_only_my_rides_newest_first_with_driver_and_rating(): void
    {
        [$ana, $ben] = [$this->user(UserRole::PASSENGER, 'Ana Reyes'), $this->user(UserRole::PASSENGER, 'Ben Cruz')];
        $this->trip([[$ana, 'COMPLETED', 0.02], [$ben, 'COMPLETED', 0.01]]);
        $done = Booking::where('passenger_id', $ana->id)->first();
        $done->forceFill(['created_at' => now()->subDay()])->save();
        RatingFeedback::create(['booking_id' => $done->id, 'passenger_id' => $ana->id, 'driver_id' => $this->driver->id, 'rating' => 4]);
        $t = $this->terminal->location;
        $pending = Booking::create(['passenger_id' => $ana->id, 'trip_type' => 'IRIDE', 'status' => 'CANCELLED',
            'pickup_location' => new Point($t->latitude, $t->longitude, 4326), 'dropoff_location' => new Point($t->latitude + 0.03, $t->longitude, 4326),
            'dropoff_address' => 'Market', 'calculated_fare' => 25, 'boarding_pin' => '9999', 'share_token' => Str::random(64)]);

        $res = $this->actingAs($ana, 'sanctum')->getJson('/api/v1/passenger/bookings')->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $pending->id)
            ->assertJsonPath('data.0.driver', null)
            ->assertJsonPath('data.1.id', $done->id)
            ->assertJsonPath('data.1.status', 'COMPLETED')
            ->assertJsonPath('data.1.fare', 15)
            ->assertJsonPath('data.1.rating', 4)
            ->assertJsonPath('data.1.driver.first_name', 'Ramon')
            ->assertJsonPath('data.1.driver.plate_number', '707-PTV')
            ->assertJsonPath('data.1.dropoff.address', 'Stop 0.02');
        $this->assertStringNotContainsString('boarding_pin', $res->getContent());
        $this->assertStringNotContainsString('Ben', $res->getContent());

        $this->getJson('/api/v1/passenger/bookings?per_page=1&page=2')->assertJsonPath('data.0.id', $done->id)->assertJsonPath('meta.last_page', 2);
    }

    public function test_rating_needs_a_finished_ride_and_valid_stars(): void
    {
        $ana = $this->user(UserRole::PASSENGER, 'Ana Reyes');
        $this->trip([[$ana, 'BOARDED', 0.02]]);
        $booking = Booking::where('passenger_id', $ana->id)->first();

        $this->actingAs($ana, 'sanctum')->postJson("/api/v1/passenger/bookings/{$booking->id}/rating", ['rating' => 5])->assertStatus(422);
        $booking->update(['status' => 'COMPLETED']);
        $this->postJson("/api/v1/passenger/bookings/{$booking->id}/rating", ['rating' => 6])->assertStatus(422)->assertJsonValidationErrors('rating');

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user(UserRole::PASSENGER, 'Stranger'), 'sanctum')
            ->postJson("/api/v1/passenger/bookings/{$booking->id}/rating", ['rating' => 5])->assertNotFound();
    }
}
