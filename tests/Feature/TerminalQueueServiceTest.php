<?php

namespace Tests\Feature;

use App\Contracts\KycProvider;
use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Exceptions\KycProviderException;
use App\Exceptions\QueueJoinException;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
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
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

class TerminalQueueServiceTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    /** Face match score the stub vendor returns; null makes it fail. */
    public ?float $faceScore = 96.0;

    /** @var list<string> */
    private array $drivers = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disks.private_vault.root' => storage_path('framework/testing/queue-vault')]);
        Storage::forgetDisk('private_vault');
        Event::fake([TerminalQueueUpdated::class]);

        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();

        $test = $this;
        $this->app->instance(KycProvider::class, new class($test) implements KycProvider
        {
            public function __construct(private readonly TerminalQueueServiceTest $test) {}

            public function verify(UploadedFile $selfie, UploadedFile $idImage, string $idType, ?string $expectedIdNumber = null): array
            {
                return [];
            }

            public function compareFaces(string $selfie, string $reference): float
            {
                return $this->test->faceScore ?? throw new KycProviderException('vendor down');
            }
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->drivers as $id) {
            Redis::del(sprintf(TerminalQueueService::LOCATION_KEY, $id));
        }
        File::deleteDirectory(storage_path('framework/testing/queue-vault'));
        parent::tearDown();
    }

    /** An approved member of the terminal's TODA with a verified license photo. */
    private function driver(string $status = 'APPROVED', bool $member = true): User
    {
        $user = User::create([
            'full_name' => 'Driver '.++$this->n, 'phone_number' => '+6391100000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => UserRole::DRIVER,
        ]);
        $this->drivers[] = $user->id;
        DriverProfile::create(['user_id' => $user->id, 'license_number' => 'Q'.$this->n, 'verification_status' => $status]);
        if ($member) {
            DriverTodaMembership::create([
                'driver_id' => $user->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'Q-'.$this->n,
                'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now(),
            ]);
        }
        $path = "drivers/{$user->id}/license.jpg";
        Storage::disk('private_vault')->put($path, 'license-photo');
        DriverDocument::create(['driver_id' => $user->id, 'document_type' => 'LTO_LICENSE', 'file_path' => $path, 'is_verified' => true]);

        return $user;
    }

    private function selfie(User $driver): string
    {
        $path = "drivers/{$driver->id}/selfie-".$this->n.'.jpg';
        Storage::disk('private_vault')->put($path, 'selfie');

        return $path;
    }

    /** A point $north metres north of the terminal. */
    private function near(float $north = 10): Point
    {
        return new Point($this->terminal->location->latitude + $north / 111_320, $this->terminal->location->longitude, 4326);
    }

    private function join(User $driver, ?Point $at = null, bool $mocked = false): TerminalQueue
    {
        return app(TerminalQueueService::class)->joinQueue($driver, $this->terminal->id, $at ?? $this->near(), $mocked, $this->selfie($driver));
    }

    private function assertRejected(string $reason, callable $attempt): QueueJoinException
    {
        try {
            $attempt();
        } catch (QueueJoinException $e) {
            $this->assertSame($reason, $e->reason, $e->getMessage());

            return $e;
        }
        $this->fail("Expected the join to be rejected with {$reason}.");
    }

    public function test_drivers_join_in_fifo_order_with_a_log_and_a_broadcast(): void
    {
        $first = $this->join($this->driver());
        $second = $this->join($this->driver());

        $this->assertSame([1, 2], [$first->queue_position, $second->queue_position]);
        $this->assertSame('WAITING', $first->status);
        $this->assertNotNull($first->joined_at);
        $this->assertDatabaseHas('queue_logs', ['driver_id' => $first->driver_id, 'event' => 'JOINED_QUEUE', 'terminal_id' => $this->terminal->id]);
        Event::assertDispatchedTimes(TerminalQueueUpdated::class, 2);
        Event::assertDispatched(TerminalQueueUpdated::class, fn ($e) => $e->terminalId === $this->terminal->id
            && $e->broadcastOn()[0]->name === "private-terminal.{$this->terminal->id}");

        $ping = json_decode(Redis::get(sprintf(TerminalQueueService::LOCATION_KEY, $first->driver_id)), true);
        $this->assertEqualsWithDelta($this->near()->latitude, $ping['lat'], 1e-9);
    }

    public function test_position_follows_the_last_live_slot(): void
    {
        $gone = $this->join($this->driver());
        $gone->update(['status' => 'OFFLINE']);
        $this->join($this->driver());                                   // position 1 again: the offline slot no longer counts
        $third = $this->join($this->driver());

        $this->assertSame(2, $third->queue_position);
    }

    public function test_mock_gps_is_rejected_and_logged(): void
    {
        $driver = $this->driver();

        $this->assertRejected(QueueJoinException::MOCK_GPS, fn () => $this->join($driver, mocked: true));
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'queue_join_mock_gps_blocked', 'model_id' => $this->terminal->id]);
        $this->assertDatabaseCount('terminal_queues', 0);
    }

    public function test_outside_the_geofence_is_rejected(): void
    {
        $driver = $this->driver();
        $radius = $this->terminal->geofence_radius_meters;

        $e = $this->assertRejected(QueueJoinException::OUTSIDE_GEOFENCE, fn () => $this->join($driver, $this->near($radius + 15)));
        $this->assertStringStartsWith('Driver outside terminal geofence.', $e->getMessage());

        $this->assertSame(1, $this->join($driver, $this->near($radius - 5))->queue_position, 'just inside the radius is fine');
    }

    public function test_distance_query_matches_known_offsets(): void
    {
        $service = app(TerminalQueueService::class);
        $this->assertEqualsWithDelta(0, $service->distanceMeters($this->terminal, $this->near(0)), 0.5);
        $this->assertEqualsWithDelta(40, $service->distanceMeters($this->terminal, $this->near(40)), 0.5);
    }

    public function test_selfie_below_90_percent_is_rejected(): void
    {
        $driver = $this->driver();

        $this->faceScore = 89.99;
        $this->assertRejected(QueueJoinException::FACE_MISMATCH, fn () => $this->join($driver));
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'queue_join_face_mismatch']);

        $this->faceScore = null;
        $e = $this->assertRejected(QueueJoinException::SELFIE_CHECK_UNAVAILABLE, fn () => $this->join($driver));
        $this->assertSame(503, $e->status);

        $this->faceScore = 90.0;
        $this->assertSame('WAITING', $this->join($driver)->status);
    }

    public function test_eligibility_rules(): void
    {
        $this->assertRejected(QueueJoinException::NOT_ELIGIBLE, fn () => $this->join($this->driver('SUSPENDED')));
        $this->assertRejected(QueueJoinException::NOT_ELIGIBLE, fn () => $this->join($this->driver(member: false)));

        $locked = $this->driver();
        DriverWallet::create(['driver_id' => $locked->id, 'balance' => -20, 'is_locked' => true]);
        $this->assertRejected(QueueJoinException::NOT_ELIGIBLE, fn () => $this->join($locked));

        $noPhoto = $this->driver();
        DriverDocument::where('driver_id', $noPhoto->id)->update(['is_verified' => false]);
        $this->assertRejected(QueueJoinException::NOT_ELIGIBLE, fn () => $this->join($noPhoto));

        $queued = $this->driver();
        $this->join($queued);
        $e = $this->assertRejected(QueueJoinException::ALREADY_QUEUED, fn () => $this->join($queued));
        $this->assertStringContainsString('#1', $e->getMessage());

        $this->terminal->update(['is_active' => false]);
        $this->assertRejected(QueueJoinException::TERMINAL_CLOSED, fn () => $this->join($this->driver()));
    }

    public function test_rejection_renders_as_json_for_the_api(): void
    {
        $response = (new QueueJoinException(QueueJoinException::OUTSIDE_GEOFENCE, 'Driver outside terminal geofence.'))->render();

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['message' => 'Driver outside terminal geofence.', 'reason' => 'OUTSIDE_GEOFENCE'], $response->getData(true));
    }
}
