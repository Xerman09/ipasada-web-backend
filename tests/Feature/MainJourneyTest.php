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
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 18: the main flow end to end through the API, the way the two apps call it. A passenger
 * signs up, books, a driver in the terminal line accepts, picks them up with the PIN, the
 * passenger raises an SOS during the ride, the driver drops them off and completes the trip, and
 * the passenger rates it. Each step is also tested in detail elsewhere; this checks they connect.
 */
class MainJourneyTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+639181117777';

    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila'));
        Event::fake([DispatchOfferSent::class, TerminalQueueUpdated::class, BookingDispatchUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->redisKeys = ['otp:'.self::PHONE, 'otp:attempts:'.self::PHONE, 'otp:throttle:phone:'.self::PHONE, 'otp:throttle:ip:10.9.9.9'];
        Redis::del(...$this->redisKeys);
    }

    protected function tearDown(): void
    {
        Redis::del(...$this->redisKeys);
        parent::tearDown();
    }

    private function queuedDriver(Terminal $terminal): User
    {
        $d = User::create(['full_name' => 'Pedro Penduko', 'phone_number' => '+639004001001', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'JR1', 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $terminal->toda_id, 'body_number' => '042', 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => '042-JRN', 'mtop_number' => 'MJ1', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'CJ1', 'engine_number' => 'EJ1']);
        TerminalQueue::create(['terminal_id' => $terminal->id, 'driver_id' => $d->id, 'queue_position' => 1, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);

        return $d;
    }

    public function test_sign_up_book_ride_sos_complete_and_rate(): void
    {
        $terminal = Terminal::firstOrFail();
        $driver = $this->queuedDriver($terminal);
        $t = $terminal->location;

        // 1. Sign up with the texted code.
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])->postJson('/api/v1/auth/otp/send', ['phone_number' => self::PHONE])->assertOk();
        $token = $this->postJson('/api/v1/auth/register-passenger', [
            'phone_number' => self::PHONE, 'otp' => '123456', 'first_name' => 'Ana', 'last_name' => 'Reyes',
            'password' => 'Tricycle#2026', 'password_confirmation' => 'Tricycle#2026', 'consent_given' => true,
            'device_fingerprint' => 'android:journey', 'birth_date' => '1995-08-21', 'sex' => 'FEMALE',
            'address_street' => '12 Rizal St.', 'address_barangay' => 'Poblacion', 'address_city' => 'Lipa City',
            'emergency_contact_name' => 'Rosa Reyes', 'emergency_contact_relationship' => 'Mother', 'emergency_contact_phone' => '+639181119999',
        ])->assertCreated()->json('token');
        $this->assertNotEmpty($token);
        $passenger = User::where('phone_number', self::PHONE)->firstOrFail();
        // Identity check done (the selfie and ID step is tested in KycTest), so cash rides are open.
        $passenger->passengerProfile->update(['kyc_tier' => 'TIER_2_VERIFIED']);
        $this->app['auth']->forgetGuards();

        // 2. Book a ride: the first driver in line gets the offer.
        $key = (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$passenger->id.':'.hash('sha256', $key);
        $bookingId = $this->withToken($token)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', [
            'trip_type' => 'IRIDE', 'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.02, 'dropoff_longitude' => $t->longitude, 'payment_method' => 'CASH',
            'booker_latitude' => $t->latitude + 0.002, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
        ])->assertCreated()->json('booking.id');
        $offer = DispatchLog::whereNull('outcome')->firstOrFail();
        $this->assertSame($driver->id, $offer->driver_id);

        // 3. The driver accepts; the passenger sees who is coming.
        $this->app['auth']->forgetGuards();
        $this->actingAs($driver, 'sanctum')->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk();
        $booking = Booking::findOrFail($bookingId);
        $this->assertSame('ACCEPTED', $booking->status);
        $tripId = $booking->trip_id;

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("/api/v1/passenger/bookings/{$bookingId}")->assertOk()
            ->assertJsonPath('booking.status', 'ACCEPTED')->assertJsonPath('dispatch.driver.plate_number', '042-JRN');

        // 4. Arrive and pick up with the passenger's PIN.
        $this->app['auth']->forgetGuards();
        $this->actingAs($driver, 'sanctum')->postJson("/api/v1/driver/trips/{$tripId}/arrive")->assertOk();
        $this->postJson("/api/v1/driver/bookings/{$bookingId}/pickup", ['boarding_pin' => $booking->boarding_pin])->assertOk()->assertJsonPath('trip_status', 'IN_PROGRESS');

        // 5. SOS during the ride reaches the command center.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson("/api/v1/trips/{$tripId}/sos", ['latitude' => $t->latitude + 0.01, 'longitude' => $t->longitude])->assertSuccessful();
        $this->assertDatabaseHas('sos_incidents', ['trip_id' => $tripId, 'reported_by_user_id' => $passenger->id, 'status' => 'TRIGGERED']);

        // 6. Drop off and complete: the fare is recorded and the commission is charged.
        $this->app['auth']->forgetGuards();
        $this->actingAs($driver, 'sanctum')->postJson("/api/v1/driver/bookings/{$bookingId}/dropoff")->assertOk()->assertJsonPath('booking_status', 'COMPLETED');
        $this->postJson("/api/v1/driver/trips/{$tripId}/complete")->assertOk()->assertJsonPath('passengers', 1);
        $this->assertSame(1, DB::table('commission_records')->where('trip_id', $tripId)->count());

        // 7. The passenger rates the ride and finds it in their history.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson("/api/v1/passenger/bookings/{$bookingId}/rating", ['rating' => 5, 'feedback' => 'Safe and polite.'])->assertSuccessful();
        $this->getJson('/api/v1/passenger/bookings')->assertOk()
            ->assertJsonPath('data.0.id', $bookingId)->assertJsonPath('data.0.status', 'COMPLETED')->assertJsonPath('data.0.rating', 5);
    }
}
