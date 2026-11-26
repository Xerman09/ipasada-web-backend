<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\TripStatusChanged;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\Terminal;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase 6 acceptance: a trip cannot start without the exact 4-digit boarding PIN.
 * The booking's PIN is 0427, so near misses (427, 04270, " 0427") must all fail.
 */
class PinVerificationTest extends TestCase
{
    use RefreshDatabase;

    private Trip $trip;

    private Booking $booking;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TripStatusChanged::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $terminal = Terminal::firstOrFail();

        $this->driver = User::create(['full_name' => 'Pin Driver', 'phone_number' => '+639005000001', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $this->driver->id, 'license_number' => 'PIN1', 'verification_status' => 'APPROVED']);
        $vehicle = Vehicle::create(['driver_id' => $this->driver->id, 'plate_number' => '427-PIN', 'mtop_number' => 'M', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C', 'engine_number' => 'E']);
        $passenger = User::create(['full_name' => 'Pin Rider', 'phone_number' => '+639005000002', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);

        $this->trip = Trip::create(['toda_id' => $terminal->toda_id, 'terminal_id' => $terminal->id, 'driver_id' => $this->driver->id,
            'vehicle_id' => $vehicle->id, 'trip_type' => 'IRIDE', 'status' => 'DRIVER_ARRIVED']);
        $p = $terminal->location;
        $this->booking = Booking::create(['trip_id' => $this->trip->id, 'passenger_id' => $passenger->id, 'trip_type' => 'IRIDE',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326),
            'boarding_pin' => '0427', 'share_token' => Str::random(64), 'status' => 'ACCEPTED', 'driver_arrived_at' => now()]);
    }

    private function pickup(array $body)
    {
        return $this->actingAs($this->driver, 'sanctum')->postJson("/api/v1/driver/bookings/{$this->booking->id}/pickup", $body);
    }

    private function assertTripNotStarted(): void
    {
        $this->assertSame('ACCEPTED', $this->booking->fresh()->status);
        $this->assertSame('DRIVER_ARRIVED', $this->trip->fresh()->status);
        $this->assertNull($this->trip->fresh()->started_at);
    }

    public static function wrongPins(): array
    {
        return [
            'different PIN' => ['1234', 422],
            'leading zero dropped' => ['427', 422],
            'extra digit' => ['04270', 422],
            'letters' => ['O427', 422],
            'digits shifted' => ['4270', 422],
        ];
    }

    #[DataProvider('wrongPins')]
    public function test_a_wrong_pin_does_not_start_the_trip(string $pin, int $status): void
    {
        $this->pickup(['boarding_pin' => $pin])->assertStatus($status);

        $this->assertTripNotStarted();
    }

    public function test_a_missing_pin_does_not_start_the_trip(): void
    {
        $this->pickup([])->assertStatus(422)->assertJsonValidationErrors('boarding_pin');
        $this->pickup(['boarding_pin' => null])->assertStatus(422);
        $this->pickup(['boarding_pin' => 427])->assertStatus(422);   // a number, not the 4-character PIN

        $this->assertTripNotStarted();
    }

    public function test_a_wrong_pin_gives_the_checklist_message(): void
    {
        $this->pickup(['boarding_pin' => '9999'])->assertStatus(422)->assertExactJson([
            'message' => 'Invalid Boarding PIN. Boarding denied.',
            'reason' => 'INVALID_PIN',
        ]);
    }

    public function test_spaces_around_the_right_digits_are_trimmed_not_a_different_pin(): void
    {
        // Laravel trims request strings, so " 0427 " is the exact PIN 0427.
        $this->pickup(['boarding_pin' => ' 0427 '])->assertOk()->assertJsonPath('trip_status', 'IN_PROGRESS');
    }

    public function test_malformed_pins_are_rejected_before_they_count_as_a_guess(): void
    {
        $this->pickup(['boarding_pin' => 'O427'])->assertStatus(422)->assertJsonPath('errors.boarding_pin.0', 'The boarding PIN is 4 digits.');
        $this->assertSame(0, RateLimiter::attempts('boarding-pin:'.$this->booking->id));
        $this->assertTripNotStarted();
    }

    public function test_only_the_exact_pin_starts_the_trip(): void
    {
        $this->pickup(['boarding_pin' => '0427'])->assertOk()->assertJsonPath('booking_status', 'BOARDED')->assertJsonPath('trip_status', 'IN_PROGRESS');

        $this->assertSame('BOARDED', $this->booking->fresh()->status);
        $this->assertSame('IN_PROGRESS', $this->trip->fresh()->status);
        $this->assertNotNull($this->trip->fresh()->started_at);
    }
}
