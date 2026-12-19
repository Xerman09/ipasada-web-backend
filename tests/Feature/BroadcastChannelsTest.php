<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\ApiTokens;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/**
 * Task 4.1: private channel authorization through POST /api/broadcasting/auth
 * (Sanctum tokens), signed by the real Reverb broadcaster.
 */
class BroadcastChannelsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Toda $toda;

    private Terminal $terminal;

    private ?string $previousBroadcaster = null;

    protected function setUp(): void
    {
        // phpunit.xml uses the "null" broadcaster, which authorizes nothing; channel rules
        // are registered at boot, so pick Reverb before the app is created. No server is contacted.
        $this->previousBroadcaster = $_ENV['BROADCAST_CONNECTION'] ?? null;
        foreach ([&$_ENV, &$_SERVER] as &$vars) {
            $vars['BROADCAST_CONNECTION'] = 'reverb';
        }
        putenv('BROADCAST_CONNECTION=reverb');

        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->toda = Toda::firstOrFail();
        $this->terminal = Terminal::where('toda_id', $this->toda->id)->firstOrFail();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $value = $this->previousBroadcaster ?? 'null';
        $_ENV['BROADCAST_CONNECTION'] = $_SERVER['BROADCAST_CONNECTION'] = $value;
        putenv("BROADCAST_CONNECTION={$value}");
    }

    private function user(UserRole $role, ?string $todaId = null): User
    {
        return User::create([
            'full_name' => $role->value.' '.++$this->n, 'phone_number' => '+6391200000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => $role, 'toda_id' => $todaId,
        ]);
    }

    /** Authorizes $user for a private channel the way the mobile apps do (Bearer token). */
    private function auth(?User $user, string $channel)
    {
        $headers = ['Accept' => 'application/json'];
        if ($user) {
            $headers['Authorization'] = 'Bearer '.ApiTokens::issue($user, 'test');
        }
        $this->app['auth']->forgetGuards();

        return $this->post('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-{$channel}"], $headers);
    }

    private function assertAllowed(?User $user, string $channel): void
    {
        $res = $this->auth($user, $channel)->assertOk();
        // A granted channel returns "<app key>:<HMAC signature>".
        $this->assertMatchesRegularExpression(
            '/^'.preg_quote((string) config('broadcasting.connections.reverb.key'), '/').':[a-f0-9]{64}$/',
            (string) $res->json('auth'),
            "expected access to {$channel}",
        );
    }

    private function assertDenied(?User $user, string $channel): void
    {
        $this->assertContains($this->auth($user, $channel)->status(), [401, 403], "expected no access to {$channel}");
    }

    public function test_terminal_channel(): void
    {
        $channel = "terminal.{$this->terminal->id}";
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $otherToda = Toda::create([
            'name' => 'Other TODA', 'code' => 'OTH-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326),
        ]);

        $this->assertAllowed($this->user(UserRole::DRIVER), $channel);
        $this->assertAllowed($this->user(UserRole::ADMIN), $channel);
        $this->assertAllowed($this->user(UserRole::SUPER_ADMIN), $channel);
        $this->assertAllowed($this->user(UserRole::TODA_PRESIDENT, $this->toda->id), $channel);
        $this->assertDenied($this->user(UserRole::TODA_PRESIDENT, $otherToda->id), $channel);
        $this->assertDenied($this->user(UserRole::PASSENGER), $channel);
        $this->assertDenied(null, $channel);
    }

    public function test_driver_channel(): void
    {
        $driver = $this->user(UserRole::DRIVER);

        $this->assertAllowed($driver, "driver.{$driver->id}");
        $this->assertAllowed($this->user(UserRole::ADMIN), "driver.{$driver->id}");
        $this->assertDenied($this->user(UserRole::DRIVER), "driver.{$driver->id}");
        $this->assertDenied($this->user(UserRole::TODA_PRESIDENT, $this->toda->id), "driver.{$driver->id}");
    }

    public function test_trip_channel(): void
    {
        $driver = $this->user(UserRole::DRIVER);
        $passenger = $this->user(UserRole::PASSENGER);
        $vehicle = Vehicle::create([
            'driver_id' => $driver->id, 'plate_number' => '123-ABC', 'mtop_number' => 'M1', 'mtop_expiration_date' => now()->addYear(),
            'chassis_number' => 'C1', 'engine_number' => 'E1',
        ]);
        $trip = Trip::create([
            'toda_id' => $this->toda->id, 'terminal_id' => $this->terminal->id, 'driver_id' => $driver->id,
            'vehicle_id' => $vehicle->id, 'trip_type' => 'IRIDE', 'status' => 'ASSIGNED',
        ]);
        Booking::create([
            'trip_id' => $trip->id, 'passenger_id' => $passenger->id, 'trip_type' => 'IRIDE',
            'pickup_location' => new Point(14.07, 121.32, 4326), 'dropoff_location' => new Point(14.08, 121.33, 4326),
            'boarding_pin' => '1234', 'share_token' => Str::random(40), 'status' => 'ACCEPTED',
        ]);

        $this->assertAllowed($driver, "trip.{$trip->id}");
        $this->assertAllowed($passenger, "trip.{$trip->id}");
        $this->assertDenied($this->user(UserRole::PASSENGER), "trip.{$trip->id}");
        $this->assertDenied($this->user(UserRole::DRIVER), "trip.{$trip->id}");
        $this->assertDenied($driver, 'trip.'.Str::uuid());
    }

    public function test_command_center_channel(): void
    {
        $this->assertAllowed($this->user(UserRole::SUPER_ADMIN), 'command-center');
        $this->assertAllowed($this->user(UserRole::ADMIN), 'command-center');
        $this->assertDenied($this->user(UserRole::TODA_PRESIDENT, $this->toda->id), 'command-center');
        $this->assertDenied($this->user(UserRole::DRIVER), 'command-center');
    }
}
