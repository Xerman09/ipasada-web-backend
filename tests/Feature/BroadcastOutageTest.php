<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\PassengerProfile;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Live updates go through Reverb. When Reverb is down, the request must still succeed: the
 * apps fall back to polling. Before this was fixed, booking a ride answered 500 although the
 * booking was saved and offered to a driver.
 */
class BroadcastOutageTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila'));
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();

        // A broadcaster that fails like Reverb does when nothing listens on its port.
        $test = $this;
        Broadcast::extend('down', fn () => new class($test) extends Broadcaster
        {
            public function __construct(private BroadcastOutageTest $test) {}

            public function auth($request) {}

            public function validAuthenticationResponse($request, $result) {}

            public function broadcast(array $channels, $event, array $payload = [])
            {
                $this->test->countAttempt();
                throw new BroadcastException('cURL error 7: Failed to connect to 127.0.0.1 port 8080');
            }
        });
        config(['broadcasting.connections.down' => ['driver' => 'down'], 'broadcasting.default' => 'down']);
    }

    public function countAttempt(): void
    {
        $this->sent++;
    }

    public function test_a_broadcast_failure_does_not_escape(): void
    {
        TerminalQueueUpdated::safeDispatch($this->terminal->id);

        $this->assertSame(1, $this->sent, 'The broadcast was attempted.');
    }

    public function test_booking_a_ride_succeeds_while_reverb_is_down(): void
    {
        $driver = User::create(['full_name' => 'Ana', 'phone_number' => '+639004100001', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $driver->id, 'license_number' => 'BO1', 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $driver->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'BO-1', 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $driver->id, 'plate_number' => '901-BRO', 'mtop_number' => 'MB1', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'CB1', 'engine_number' => 'EB1']);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $driver->id, 'queue_position' => 1, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);

        $passenger = User::create(['full_name' => 'Rider', 'phone_number' => '+639004100099', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $passenger->id, 'kyc_tier' => 'TIER_2_VERIFIED']);
        $t = $this->terminal->location;
        $key = (string) Str::uuid();

        try {
            $this->actingAs($passenger, 'sanctum')->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', [
                'trip_type' => 'IRIDE', 'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
                'dropoff_latitude' => $t->latitude + 0.02, 'dropoff_longitude' => $t->longitude, 'payment_method' => 'CASH',
                'booker_latitude' => $t->latitude + 0.002, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
            ])->assertCreated();
        } finally {
            Redis::del('idempotency:booking:'.$passenger->id.':'.hash('sha256', $key));
        }

        $this->assertSame(1, Booking::count());
        $this->assertSame('OFFERED', TerminalQueue::where('driver_id', $driver->id)->value('status'));
        $this->assertGreaterThan(0, $this->sent, 'The offer was broadcast (and failed).');
    }
}
