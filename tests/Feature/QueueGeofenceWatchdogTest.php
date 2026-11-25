<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\TerminalQueueUpdated;
use App\Jobs\VerifyQueuedDriversGeofenceJob;
use App\Models\QueueLog;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Services\TerminalQueueService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class QueueGeofenceWatchdogTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    /** @var list<string> */
    private array $drivers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TerminalQueueUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
    }

    protected function tearDown(): void
    {
        foreach ($this->drivers as $id) {
            Redis::del(sprintf(TerminalQueueService::LOCATION_KEY, $id));
        }
        parent::tearDown();
    }

    /**
     * A queued driver. $north: metres north of the terminal for their last GPS fix (null = no fix).
     * $seenSecondsAgo: age of both the heartbeat and the fix.
     */
    private function queued(?float $north = 5, int $seenSecondsAgo = 10, string $status = 'WAITING'): TerminalQueue
    {
        $driver = User::create([
            'full_name' => 'Driver '.++$this->n, 'phone_number' => '+6391000000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => UserRole::DRIVER,
        ]);
        $this->drivers[] = $driver->id;

        if ($north !== null) {
            Redis::setex(sprintf(TerminalQueueService::LOCATION_KEY, $driver->id), 600, json_encode([
                'lat' => $this->terminal->location->latitude + $north / 111_320,
                'lng' => $this->terminal->location->longitude,
                'at' => now()->subSeconds($seenSecondsAgo)->toIso8601String(),
            ]));
        }

        return TerminalQueue::create([
            'terminal_id' => $this->terminal->id, 'driver_id' => $driver->id, 'queue_position' => $this->n,
            'status' => $status, 'joined_at' => now()->subMinutes(10), 'last_heartbeat_at' => now()->subSeconds($seenSecondsAgo),
        ]);
    }

    private function runWatchdog(): array
    {
        return app()->call([new VerifyQueuedDriversGeofenceJob, 'handle']);
    }

    public function test_driver_who_left_the_geofence_is_removed_and_the_line_moves_up(): void
    {
        $first = $this->queued();
        $leaver = $this->queued($this->terminal->geofence_radius_meters + 30);
        $third = $this->queued();
        $fourth = $this->queued();

        $this->assertSame(['stale' => 0, 'outside' => 1], $this->runWatchdog());

        $this->assertSame('OFFLINE', $leaver->fresh()->status);
        $this->assertSame([1, 2, 3], [$first->fresh()->queue_position, $third->fresh()->queue_position, $fourth->fresh()->queue_position]);
        $log = QueueLog::where('driver_id', $leaver->driver_id)->firstOrFail();
        $this->assertSame('EXITED_GEOFENCE_AUTO_REMOVED', $log->event);
        $this->assertStringContainsString('Left the terminal geofence', $log->notes);
        Event::assertDispatchedTimes(TerminalQueueUpdated::class, 1);
        Event::assertDispatched(TerminalQueueUpdated::class, fn ($e) => $e->terminalId === $this->terminal->id && $e->reason === 'auto_removed');
    }

    public function test_heartbeat_older_than_two_minutes_removes_the_driver(): void
    {
        $fresh = $this->queued(seenSecondsAgo: 119);
        $stale = $this->queued(seenSecondsAgo: 125);
        $silent = $this->queued(north: null, seenSecondsAgo: 300);

        $this->assertSame(['stale' => 2, 'outside' => 0], $this->runWatchdog());

        $this->assertSame('WAITING', $fresh->fresh()->status);
        $this->assertSame(1, $fresh->fresh()->queue_position);
        $this->assertSame('OFFLINE', $stale->fresh()->status);
        $this->assertSame('OFFLINE', $silent->fresh()->status);
        $this->assertStringContainsString('No heartbeat for', QueueLog::where('driver_id', $stale->driver_id)->value('notes'));
    }

    public function test_a_recent_gps_fix_counts_as_a_heartbeat(): void
    {
        $entry = $this->queued(seenSecondsAgo: 30);
        $entry->update(['last_heartbeat_at' => now()->subMinutes(10)]);

        $this->assertSame(['stale' => 0, 'outside' => 0], $this->runWatchdog());
        $this->assertSame('WAITING', $entry->fresh()->status);
    }

    public function test_only_waiting_drivers_are_checked_and_nothing_changes_when_all_is_well(): void
    {
        $offered = $this->queued(north: 500, status: 'OFFERED');
        $onTrip = $this->queued(north: 500, status: 'ON_TRIP');
        $ok = $this->queued();

        $this->assertSame(['stale' => 0, 'outside' => 0], $this->runWatchdog());
        $this->assertSame('OFFERED', $offered->fresh()->status);
        $this->assertSame('ON_TRIP', $onTrip->fresh()->status);
        $this->assertSame('WAITING', $ok->fresh()->status);
        $this->assertDatabaseCount('queue_logs', 0);
        Event::assertNotDispatched(TerminalQueueUpdated::class);
    }

    public function test_it_is_scheduled_every_minute(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'verify-queued-drivers-geofence');

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
