<?php

namespace Tests\Feature;

use App\Enums\UserRole;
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
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase 4 acceptance: concurrent queue joins from separate PHP processes get unique,
 * gap-free FIFO positions, and one driver can never hold two live slots.
 *
 * Uses committed data (DatabaseMigrations), the real Redis lock and the fake eKYC
 * face match, so it is slower than the other tests (each process boots the app).
 */
class QueueConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private const WORKERS = 10;

    private Terminal $terminal;

    /** @var list<string> */
    private array $driverIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disks.private_vault.root' => $this->vaultRoot()]);
        Storage::forgetDisk('private_vault');
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
    }

    protected function tearDown(): void
    {
        foreach ($this->driverIds as $id) {
            Redis::del(sprintf(TerminalQueueService::LOCATION_KEY, $id));
        }
        Redis::del("lock:terminal_queue:{$this->terminal->id}");
        File::deleteDirectory($this->vaultRoot());
        parent::tearDown();
    }

    private function vaultRoot(): string
    {
        return storage_path('framework/testing/concurrency-vault');
    }

    private function driver(int $i): array
    {
        $user = User::create([
            'full_name' => "Racer {$i}", 'phone_number' => '+6390800000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => UserRole::DRIVER,
        ]);
        $this->driverIds[] = $user->id;
        DriverProfile::create(['user_id' => $user->id, 'license_number' => "RACE{$i}", 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create([
            'driver_id' => $user->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => "R-{$i}",
            'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now(),
        ]);
        Storage::disk('private_vault')->put("drivers/{$user->id}/license.jpg", 'photo');
        Storage::disk('private_vault')->put("drivers/{$user->id}/selfie.jpg", 'selfie');
        DriverDocument::create(['driver_id' => $user->id, 'document_type' => 'LTO_LICENSE', 'file_path' => "drivers/{$user->id}/license.jpg", 'is_verified' => true]);

        return [$user->id, "drivers/{$user->id}/selfie.jpg"];
    }

    /**
     * Starts one worker per [driverId, selfiePath] at the same instant.
     *
     * @return list<array{ok: bool, position?: int, error?: string}>
     */
    private function race(array $jobs): array
    {
        $startAt = microtime(true) + 6;   // time for every process to boot first
        $env = [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'itrike_test',
            'CACHE_STORE' => 'redis', 'REDIS_PREFIX' => 'itrike_test_', 'BROADCAST_CONNECTION' => 'null',
            'KYC_DRIVER' => 'fake', 'QUEUE_TEST_VAULT' => $this->vaultRoot(),
        ];

        $processes = array_map(function (array $job) use ($startAt, $env) {
            $p = new Process([PHP_BINARY, base_path('tests/Support/queue_join_worker.php'), $job[0], $this->terminal->id, $job[1], (string) $startAt], base_path(), $env, null, 60);
            $p->start();

            return $p;
        }, $jobs);

        return array_map(function (Process $p) {
            $p->wait();
            $line = trim((string) collect(explode("\n", $p->getOutput()))->filter()->last());

            return json_decode($line, true) ?? ['ok' => false, 'error' => 'no output: '.$p->getErrorOutput()];
        }, $processes);
    }

    public function test_concurrent_joins_get_unique_gap_free_positions(): void
    {
        $jobs = array_map(fn ($i) => $this->driver($i), range(1, self::WORKERS));

        $results = $this->race($jobs);

        $this->assertSame([], array_values(array_filter($results, fn ($r) => ! $r['ok'])), 'every join should succeed');
        $positions = TerminalQueue::where('terminal_id', $this->terminal->id)->where('status', 'WAITING')->pluck('queue_position')->sort()->values()->all();
        $this->assertSame(range(1, self::WORKERS), $positions, 'positions are 1..N with no duplicates or gaps');
        $this->assertSame(self::WORKERS, QueueLog::where('event', 'JOINED_QUEUE')->count());
    }

    public function test_the_same_driver_joining_at_once_gets_one_slot(): void
    {
        $job = $this->driver(1);

        $results = $this->race(array_fill(0, 4, $job));

        $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']), 'exactly one join wins: '.json_encode($results));
        $this->assertSame(1, TerminalQueue::where('driver_id', $job[0])->count());
        foreach (array_filter($results, fn ($r) => ! $r['ok']) as $loser) {
            $this->assertMatchesRegularExpression('/already|Duplicate|Unique/i', $loser['error']);
        }
    }
}
