<?php

namespace Tests\Feature;

use App\Contracts\KycProvider;
use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Jobs\VerifyQueuedDriversGeofenceJob;
use App\Models\DestinationQrCode;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\QueueLog;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Services\TerminalQueueService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DriverQueueApiTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    /** @var list<string> */
    private array $drivers = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disks.private_vault.root' => storage_path('framework/testing/queue-api-vault')]);
        Storage::forgetDisk('private_vault');
        Event::fake([TerminalQueueUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();

        $this->app->instance(KycProvider::class, new class implements KycProvider
        {
            public function verify(UploadedFile $selfie, UploadedFile $idImage, string $idType, ?string $expectedIdNumber = null): array
            {
                return [];
            }

            public function compareFaces(string $selfie, string $reference): float
            {
                return 97.0;
            }
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->drivers as $id) {
            Redis::del(sprintf(TerminalQueueService::LOCATION_KEY, $id));
        }
        File::deleteDirectory(storage_path('framework/testing/queue-api-vault'));
        parent::tearDown();
    }

    private function driver(): User
    {
        $user = User::create([
            'full_name' => 'Driver '.++$this->n, 'phone_number' => '+6390900000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => UserRole::DRIVER,
        ]);
        $this->drivers[] = $user->id;
        DriverProfile::create(['user_id' => $user->id, 'license_number' => 'A'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create([
            'driver_id' => $user->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'A-'.$this->n,
            'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now(),
        ]);
        Storage::disk('private_vault')->put("drivers/{$user->id}/license.jpg", 'photo');
        DriverDocument::create(['driver_id' => $user->id, 'document_type' => 'LTO_LICENSE', 'file_path' => "drivers/{$user->id}/license.jpg", 'is_verified' => true]);

        return $user;
    }

    private function at(float $north): array
    {
        return ['latitude' => $this->terminal->location->latitude + $north / 111_320, 'longitude' => $this->terminal->location->longitude];
    }

    private function join(User $driver, float $north = 5, bool $mock = false)
    {
        return $this->actingAs($driver, 'sanctum')->post('/api/v1/driver/queue/join', [
            'terminal_id' => $this->terminal->id, ...$this->at($north), 'is_mock_gps' => $mock ? '1' : '0',
            'selfie_image' => UploadedFile::fake()->image('selfie.jpg'),
        ], ['Accept' => 'application/json']);
    }

    public function test_join_returns_position_wait_and_telemetry(): void
    {
        $first = $this->driver();
        $this->join($first)->assertCreated()->assertJsonPath('position', 1)->assertJsonPath('drivers_ahead', 0);

        $second = $this->driver();
        $this->join($second)->assertCreated()->assertJsonPath('message', 'You are #2 in the queue.')
            ->assertJsonPath('estimated_wait_minutes', 5)
            ->assertJsonPath('terminal.drivers_in_line', 2)
            ->assertJsonPath('terminal.name', $this->terminal->name)
            ->assertJsonPath('terminal.your_distance_meters', 5)
            ->assertJsonPath('check_in_method', 'GPS');

        $selfie = DriverDocument::where('driver_id', $second->id)->where('document_type', 'PRE_SHIFT_SELFIE')->firstOrFail();
        $this->assertMatchesRegularExpression("#^drivers/{$second->id}/selfies/[a-f0-9]{64}\\.jpg$#", $selfie->file_path);
        Storage::disk('private_vault')->assertExists($selfie->file_path);
    }

    public function test_mock_gps_is_rejected_with_422(): void
    {
        $this->join($this->driver(), mock: true)->assertStatus(422)->assertJsonPath('reason', 'MOCK_GPS');
        $this->assertDatabaseCount('terminal_queues', 0);
    }

    public function test_outside_geofence_and_validation_errors(): void
    {
        $driver = $this->driver();
        $this->join($driver, $this->terminal->geofence_radius_meters + 40)->assertStatus(422)->assertJsonPath('reason', 'OUTSIDE_GEOFENCE');

        $this->postJson('/api/v1/driver/queue/join', ['terminal_id' => $this->terminal->id])->assertStatus(422)
            ->assertJsonValidationErrors(['latitude', 'longitude', 'is_mock_gps', 'selfie_image']);
    }

    public function test_qr_check_in_allows_gps_drift_and_the_watchdog_respects_it(): void
    {
        $qr = DestinationQrCode::create([
            'toda_id' => $this->terminal->toda_id, 'qr_type' => 'TERMINAL_CHECKIN', 'terminal_id' => $this->terminal->id,
            'landmark_name' => 'Terminal poster', 'destination_location' => $this->terminal->location, 'qr_hash' => str_repeat('ab', 32),
        ]);
        $driver = $this->driver();
        $drift = $this->terminal->geofence_radius_meters + 120;   // outside the geofence, inside the 300 m QR allowance

        $this->actingAs($driver, 'sanctum')->post('/api/v1/driver/queue/checkin-qr', [
            'qr' => 'http://localhost:8001/api/v1/qr/'.$qr->qr_hash, ...$this->at($drift), 'is_mock_gps' => '0',
            'selfie_image' => UploadedFile::fake()->image('s.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('check_in_method', 'QR')->assertJsonPath('terminal.allowed_distance_meters', 300);
        $this->assertStringContainsString('QR check-in', QueueLog::where('event', 'JOINED_QUEUE')->value('notes'));

        app()->call([new VerifyQueuedDriversGeofenceJob, 'handle']);
        $this->assertSame('WAITING', TerminalQueue::where('driver_id', $driver->id)->value('status'), 'drift within the QR allowance is kept');

        // Too far even for QR, a landmark code, or an unknown code.
        $other = $this->driver();
        $this->actingAs($other, 'sanctum')->post('/api/v1/driver/queue/checkin-qr', [
            'qr' => $qr->qr_hash, ...$this->at(400), 'is_mock_gps' => '0', 'selfie_image' => UploadedFile::fake()->image('s.jpg'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('reason', 'OUTSIDE_GEOFENCE');
        $qr->update(['qr_type' => 'DESTINATION_LANDMARK']);
        $this->post('/api/v1/driver/queue/checkin-qr', [
            'qr' => $qr->qr_hash, ...$this->at(5), 'is_mock_gps' => '0', 'selfie_image' => UploadedFile::fake()->image('s.jpg'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('reason', 'NOT_ELIGIBLE');
    }

    public function test_heartbeat_keeps_the_slot_alive(): void
    {
        $driver = $this->driver();
        $this->join($driver);
        TerminalQueue::where('driver_id', $driver->id)->update(['last_heartbeat_at' => now()->subMinutes(5)]);
        Redis::del(sprintf(TerminalQueueService::LOCATION_KEY, $driver->id));

        $this->postJson('/api/v1/driver/queue/heartbeat', [...$this->at(8), 'is_mock_gps' => false])->assertOk()->assertJsonPath('terminal.your_distance_meters', 8);
        app()->call([new VerifyQueuedDriversGeofenceJob, 'handle']);
        $this->assertSame('WAITING', TerminalQueue::where('driver_id', $driver->id)->value('status'));

        $this->postJson('/api/v1/driver/queue/heartbeat', [...$this->at(8), 'is_mock_gps' => true])->assertStatus(422)->assertJsonPath('reason', 'MOCK_GPS');
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'queue_heartbeat_mock_gps_blocked']);
    }

    public function test_leave_shifts_everyone_behind(): void
    {
        [$a, $b, $c] = [$this->driver(), $this->driver(), $this->driver()];
        foreach ([$a, $b, $c] as $d) {
            $this->join($d)->assertCreated();
        }

        $this->actingAs($a, 'sanctum')->postJson('/api/v1/driver/queue/leave')->assertOk()->assertJsonPath('in_queue', false);
        $this->postJson('/api/v1/driver/queue/leave')->assertNotFound();

        $this->actingAs($c, 'sanctum')->getJson('/api/v1/driver/queue/status')->assertOk()->assertJsonPath('position', 2);
        $this->assertDatabaseHas('queue_logs', ['driver_id' => $a->id, 'event' => 'LEFT_QUEUE']);
        Event::assertDispatched(TerminalQueueUpdated::class, fn ($e) => $e->reason === 'driver_left');
    }

    public function test_walkin_departure_by_driver_one_moves_driver_two_up(): void
    {
        [$a, $b] = [$this->driver(), $this->driver()];
        $this->join($a);
        $this->join($b);

        $this->actingAs($b, 'sanctum')->postJson('/api/v1/driver/queue/depart-walkin')->assertStatus(409);

        $this->actingAs($a, 'sanctum')->postJson('/api/v1/driver/queue/depart-walkin')->assertOk()
            ->assertJsonPath('next_driver.driver_id', $b->id);
        $this->assertDatabaseHas('queue_logs', ['driver_id' => $a->id, 'event' => 'WALKIN_DEPARTED']);
        $this->assertSame(1, TerminalQueue::where('driver_id', $b->id)->value('queue_position'));
        $this->assertSame('OFFLINE', TerminalQueue::where('driver_id', $a->id)->value('status'));

        // Back at the terminal, driver A can rejoin at the end.
        $this->join($a)->assertCreated()->assertJsonPath('position', 2);
    }

    public function test_president_records_walkin_for_their_own_terminal_only(): void
    {
        [$a, $b] = [$this->driver(), $this->driver()];
        $this->join($a);
        $this->join($b);
        $president = User::create(['full_name' => 'Pres', 'phone_number' => '+639090000099', 'password' => 'unused-password',
            'role' => UserRole::TODA_PRESIDENT, 'toda_id' => $this->terminal->toda_id]);
        $outsider = User::create(['full_name' => 'Out', 'phone_number' => '+639090000098', 'password' => 'unused-password', 'role' => UserRole::TODA_PRESIDENT]);

        $this->actingAs($outsider, 'sanctum')->postJson('/api/v1/driver/queue/depart-walkin', ['terminal_id' => $this->terminal->id])->assertForbidden();

        $this->actingAs($president, 'sanctum')->postJson('/api/v1/driver/queue/depart-walkin', ['terminal_id' => $this->terminal->id])
            ->assertOk()->assertJsonPath('departed_driver_id', $a->id);
        $this->assertStringContainsString('TODA president', QueueLog::where('event', 'WALKIN_DEPARTED')->value('notes'));

        // Presidents cannot use the driver-only endpoints.
        $this->postJson('/api/v1/driver/queue/leave')->assertForbidden();
    }

    public function test_wait_estimate_uses_recent_departures(): void
    {
        foreach ([40, 28, 16] as $minutesAgo) {   // one departure every 12 minutes
            $log = QueueLog::create(['terminal_id' => $this->terminal->id, 'driver_id' => $this->driver()->id, 'event' => 'WALKIN_DEPARTED']);
            $log->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
        }
        $this->join($this->driver());
        $this->join($this->driver())->assertJsonPath('estimated_wait_minutes', 12)->assertJsonPath('terminal.departures_last_2h', 3);
    }

    public function test_status_when_not_queued_and_access_rules(): void
    {
        $this->actingAs($this->driver(), 'sanctum')->getJson('/api/v1/driver/queue/status')->assertOk()->assertExactJson(['in_queue' => false]);

        $pending = $this->driver();
        $pending->driverProfile->update(['verification_status' => 'SUBMITTED']);
        $this->actingAs($pending, 'sanctum')->getJson('/api/v1/driver/queue/status')->assertForbidden();

        $passenger = User::create(['full_name' => 'P', 'phone_number' => '+639090000097', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        $this->actingAs($passenger, 'sanctum')->getJson('/api/v1/driver/queue/status')->assertForbidden();
    }

    public function test_mid_shift_selfie_check_through_the_api(): void
    {
        $driver = $this->driver();
        $this->join($driver)->assertCreated()->assertJsonPath('selfie_check_due_at', null);
        $entry = TerminalQueue::where('driver_id', $driver->id)->firstOrFail();
        // A check is set 3 to 4 hours after joining.
        $this->assertTrue($entry->next_selfie_check_at->between(now()->addMinutes(179), now()->addMinutes(241)));

        // Nothing to send yet.
        $this->post('/api/v1/driver/queue/selfie-check', ['selfie_image' => UploadedFile::fake()->image('s.jpg')], ['Accept' => 'application/json'])->assertStatus(409);

        // Time for the check: the heartbeat asks for it, and a matching selfie keeps the place.
        $entry->update(['next_selfie_check_at' => now()->subMinute()]);
        $due = $this->postJson('/api/v1/driver/queue/heartbeat', [...$this->at(5), 'is_mock_gps' => false])->assertOk()->json('selfie_check_due_at');
        $this->assertNotNull($due);
        $this->post('/api/v1/driver/queue/selfie-check', ['selfie_image' => UploadedFile::fake()->image('s.jpg')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('selfie_check_due_at', null)->assertJsonPath('in_queue', true);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'selfie_check_passed']);

        // Missing it: the next heartbeat after the 10 minutes takes the driver out of line.
        $entry->refresh()->update(['next_selfie_check_at' => now()->subMinute()]);
        $this->postJson('/api/v1/driver/queue/heartbeat', [...$this->at(5), 'is_mock_gps' => false])->assertOk();
        $this->travel(11)->minutes();
        $this->postJson('/api/v1/driver/queue/heartbeat', [...$this->at(5), 'is_mock_gps' => false])->assertOk()
            ->assertJsonPath('in_queue', false)->assertJsonPath('removed_reason', 'SELFIE_CHECK_MISSED');
    }
}
