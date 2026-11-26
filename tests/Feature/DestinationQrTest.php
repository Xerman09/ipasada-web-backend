<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DestinationQrCode;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

class DestinationQrTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::with('toda')->firstOrFail();
    }

    private function qr(string $type = 'DESTINATION_LANDMARK', ?float $fixedFare = null, float $northMeters = 2500): DestinationQrCode
    {
        static $n = 0;
        $loc = $this->terminal->location;

        return DestinationQrCode::create([
            'toda_id' => $this->terminal->toda_id,
            'qr_type' => $type,
            'terminal_id' => $type === 'TERMINAL_CHECKIN' ? $this->terminal->id : null,
            'landmark_name' => $type === 'TERMINAL_CHECKIN' ? 'Terminal check-in' : 'Municipal Hall',
            'destination_location' => $type === 'TERMINAL_CHECKIN' ? $loc : new Point($loc->latitude + $northMeters / 111_195, $loc->longitude, 4326),
            'qr_hash' => hash('sha256', 'qr'.++$n),
            'fixed_fare' => $fixedFare,
        ]);
    }

    public function test_landmark_returns_name_coordinates_toda_and_fixed_fare(): void
    {
        $qr = $this->qr(fixedFare: 25)->fresh();   // coordinates as stored in MySQL

        $this->getJson("/api/v1/qr/{$qr->qr_hash}")->assertOk()->assertJson([
            'qr_type' => 'DESTINATION_LANDMARK',
            'landmark_name' => 'Municipal Hall',
            'destination' => ['latitude' => $qr->destination_location->latitude, 'longitude' => $qr->destination_location->longitude],
            'toda' => ['id' => $this->terminal->toda_id, 'code' => $this->terminal->toda->code],
            'fixed_fare' => 25.0,
            'fare_estimates' => null,
        ]);
    }

    public function test_landmark_without_fixed_fare_estimates_from_the_callers_pickup(): void
    {
        $qr = $this->qr(northMeters: 2500);
        $loc = $this->terminal->location;

        $this->getJson("/api/v1/qr/{$qr->qr_hash}")->assertOk()->assertJsonPath('fixed_fare', null)->assertJsonPath('fare_estimates', null);

        $res = $this->getJson("/api/v1/qr/{$qr->qr_hash}?latitude={$loc->latitude}&longitude={$loc->longitude}")->assertOk();
        $this->assertEqualsWithDelta(2500, $res->json('fare_estimates.IRIDE.distance_meters'), 2);
        $this->assertGreaterThanOrEqual(22.5, $res->json('fare_estimates.IRIDE.total'));   // 15 + 1.5 km x 5, more at peak or night
        $this->assertNotNull($res->json('fare_estimates.WERIDE.total'));

        $this->getJson("/api/v1/qr/{$qr->qr_hash}?latitude=200&longitude=1")->assertStatus(422);
    }

    public function test_terminal_checkin_tells_a_driver_whether_they_can_check_in(): void
    {
        $qr = $this->qr('TERMINAL_CHECKIN');

        $this->getJson("/api/v1/qr/{$qr->qr_hash}")->assertOk()
            ->assertJsonPath('terminal.id', $this->terminal->id)
            ->assertJsonPath('terminal.qr_allowed_distance_meters', 300)
            ->assertJsonPath('check_in.eligible', null)
            ->assertJsonPath('check_in.endpoint', '/api/v1/driver/queue/checkin-qr');

        $driver = User::create(['full_name' => 'Kiko', 'phone_number' => '+639060000001', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $driver->id, 'license_number' => 'K1', 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $driver->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'K-1', 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        $token = $driver->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson("/api/v1/qr/{$qr->qr_hash}")->assertOk()->assertJsonPath('check_in.eligible', true);

        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $driver->id, 'queue_position' => 1, 'status' => 'WAITING']);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("/api/v1/qr/{$qr->qr_hash}")->assertOk()
            ->assertJsonPath('check_in.eligible', false)->assertJsonPath('check_in.reason', 'ALREADY_QUEUED');
    }

    public function test_unknown_malformed_and_retired_codes(): void
    {
        $this->getJson('/api/v1/qr/'.str_repeat('0', 64))->assertNotFound();
        $this->getJson('/api/v1/qr/not-a-hash')->assertNotFound();

        $qr = $this->qr();
        $qr->delete();
        $this->getJson("/api/v1/qr/{$qr->qr_hash}")->assertStatus(410)
            ->assertJsonPath('message', 'This QR code was retired by the TODA. Ask the TODA for the current poster.');

        // Upper-case scans resolve too.
        $live = $this->qr();
        $this->getJson('/api/v1/qr/'.strtoupper($live->qr_hash))->assertOk();
    }
}
