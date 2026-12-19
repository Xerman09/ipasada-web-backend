<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Jobs\QueueHeartbeatJob;
use App\Models\SystemActivityLog;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\User;
use App\Services\AlertService;
use App\Services\BackupService;
use App\Services\GoLiveChecklist;
use App\Services\SmsService;
use App\Services\SystemHealthService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Phase 11: backups, the go-live checklist, the uptime check, alert emails and security headers.
 * (The restore check creates a scratch database, which would commit the test transaction; it is
 * exercised against a real database with `php artisan itrike:backup:check`.)
 */
class OperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        config(['operations.backups.disk' => 'backups-test']);
        config(['filesystems.disks.backups-test' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/backups-test')]]);
        Storage::fake('backups-test');
        Storage::fake('private_vault');
    }

    public function test_the_database_dump_keeps_rows_and_map_columns(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'dump');
        app(BackupService::class)->dumpDatabase($file);
        $sql = implode('', gzfile($file));
        @unlink($file);

        $terminal = Terminal::firstOrFail();
        $this->assertStringContainsString('CREATE TABLE `terminals`', $sql);
        $this->assertStringContainsString("'{$terminal->id}'", $sql);
        $this->assertMatchesRegularExpression('/INSERT INTO `terminals` .*0x[0-9A-F]{40,}/', $sql, 'the location is written as hex');
        $this->assertStringNotContainsString('`active_body_virtual`', strstr($sql, 'INSERT INTO `driver_toda_memberships`') ?: '', 'generated columns are left out');
    }

    public function test_backup_writes_files_prunes_old_ones_and_is_logged(): void
    {
        Storage::disk('private_vault')->put('drivers/a/license.png', 'fake');
        $disk = Storage::disk('backups-test');
        $disk->put('backups/ipasada-db-20200101-020000.sql.gz', 'old');

        $this->artisan('itrike:backup')->assertSuccessful();

        $files = collect($disk->files('backups'));
        $this->assertTrue($files->contains(fn ($f) => preg_match('/ipasada-db-\d{8}-\d{6}\.sql\.gz$/', $f) === 1));
        $this->assertFalse($disk->exists('backups/ipasada-db-20200101-020000.sql.gz'), 'older than 14 days is pruned');
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'backup_completed']);
        $this->assertCount(1, app(BackupService::class)->list() ? array_filter(app(BackupService::class)->list(), fn ($b) => str_ends_with($b['path'], '.sql.gz')) : []);
    }

    public function test_backups_are_copied_off_the_server(): void
    {
        config(['operations.backups.copy_disk' => 'offsite-test']);
        config(['filesystems.disks.offsite-test' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/offsite-test')]]);
        $offsite = Storage::fake('offsite-test');
        $offsite->put('backups/ipasada-db-20200101-020000.sql.gz', 'old');

        $this->artisan('itrike:backup')->expectsOutputToContain('Copied off the server to: offsite-test')->assertSuccessful();

        $local = collect(Storage::disk('backups-test')->files('backups'));
        $this->assertNotEmpty($local);
        foreach ($local as $file) {
            $this->assertTrue($offsite->exists($file), "{$file} was copied");
            $this->assertSame(Storage::disk('backups-test')->size($file), $offsite->size($file));
        }
        $this->assertFalse($offsite->exists('backups/ipasada-db-20200101-020000.sql.gz'), 'old copies are pruned too');
        $this->assertSame('offsite-test', SystemActivityLog::where('action', 'backup_completed')->latest()->first()->new_values['copied_to']);

        $this->app['env'] = 'production';
        $copy = collect(app(GoLiveChecklist::class)->items())->firstWhere('label', 'Off-server copy');
        $this->assertSame('ok', $copy['status']);
    }

    public function test_a_failed_copy_keeps_the_local_backup_and_alerts(): void
    {
        config(['mail.default' => 'array']);
        Cache::flush();
        config(['operations.backups.copy_disk' => 'offsite-test', 'operations.alerts.email' => 'ops@example.test', 'operations.alerts.always' => true]);
        $broken = \Mockery::mock(Filesystem::class);
        $broken->shouldReceive('writeStream')->andThrow(new \RuntimeException('Could not reach the bucket'));
        Storage::set('offsite-test', $broken);

        $this->artisan('itrike:backup')->expectsOutputToContain('Not copied off the server: Could not reach the bucket')->assertSuccessful();

        $this->assertNotEmpty(Storage::disk('backups-test')->files('backups'), 'the local backup is kept');
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'backup_copy_failed']);
        $subjects = collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage()->getSubject())->all();
        $this->assertSame(['[iPasada] Backups were not copied off the server'], $subjects);

        $this->app['env'] = 'production';
        $copy = collect(app(GoLiveChecklist::class)->items())->firstWhere('label', 'Off-server copy');
        $this->assertSame('fail', $copy['status']);
        $this->assertStringContainsString('Could not reach the bucket', $copy['detail']);
    }

    public function test_production_without_an_off_server_copy_fails_preflight(): void
    {
        config(['operations.backups.disk' => 'local', 'operations.backups.copy_disk' => null]);
        $this->app['env'] = 'production';
        $copy = collect(app(GoLiveChecklist::class)->items())->firstWhere('label', 'Off-server copy');
        $this->assertSame('fail', $copy['status']);
    }

    public function test_preflight_checklist_and_health_page(): void
    {
        $this->artisan('itrike:preflight')->expectsOutputToContain('Scheduled tasks')->assertFailed();

        SystemHealthService::beat();
        SystemActivityLog::create(['action' => 'backup_completed', 'new_values' => ['database' => 'x']]);
        $this->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create())->get('/admin/health')->assertOk()
            ->assertSee('Go-live checklist')->assertSee('Backups')->assertSee('Off-server copy');
    }

    public function test_uptime_check_follows_the_scheduler(): void
    {
        config(['operations.health_token' => 'monitor-token']);
        $monitor = ['X-Health-Token' => 'monitor-token'];
        Cache::forget(SystemHealthService::HEARTBEAT_KEY);
        $this->getJson('/health/ping', $monitor)->assertStatus(503)->assertJson(['ok' => false, 'database' => true, 'scheduler' => false]);
        SystemHealthService::beat();
        $this->getJson('/health/ping', $monitor)->assertOk()->assertJson(['ok' => true]);
    }

    /** VULN-024: without the monitor token the uptime check says only up or down. */
    public function test_uptime_check_hides_the_breakdown_from_strangers(): void
    {
        Cache::forget(SystemHealthService::HEARTBEAT_KEY);
        $this->getJson('/health/ping')->assertStatus(503)->assertExactJson(['ok' => false]);
        SystemHealthService::beat();
        $this->getJson('/health/ping')->assertOk()->assertExactJson(['ok' => true]);

        // No token set on the server: an empty header gets nothing more.
        config(['operations.health_token' => null]);
        $this->getJson('/health/ping', ['X-Health-Token' => ''])->assertExactJson(['ok' => true]);

        // A wrong token, or the token in the URL, gets nothing more either.
        config(['operations.health_token' => 'monitor-token']);
        $this->getJson('/health/ping', ['X-Health-Token' => 'guess'])->assertExactJson(['ok' => true]);
        $this->getJson('/health/ping?token=monitor-token')->assertExactJson(['ok' => true]);
        $this->getJson('/health/ping', ['X-Health-Token' => 'monitor-token'])->assertOk()
            ->assertJsonStructure(['ok', 'database', 'redis', 'scheduler', 'queue', 'reverb']);
    }

    /** Phase 32.5: alerts when the queue workers, Reverb or the scheduler stop. */
    public function test_stopped_workers_and_reverb_are_alerted(): void
    {
        config(['mail.default' => 'array', 'operations.alerts.email' => 'ops@example.test', 'operations.alerts.always' => true]);
        $subjects = fn () => collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())
            ->map(fn ($m) => $m->getOriginalMessage()->getSubject())->all();
        $health = app(SystemHealthService::class);
        SystemHealthService::beat();

        // Queue workers: judged by the heartbeat job the scheduler queues every minute.
        $this->assertNull($health->queueWorker()['ok'], 'the sync queue needs no workers');
        config(['queue.default' => 'redis']);
        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($e) => $e->description === 'queue-heartbeat'));
        (new QueueHeartbeatJob)->handle();
        $this->assertTrue($health->queueWorker()['ok']);
        $this->travel(SystemHealthService::QUEUE_STALE_MINUTES + 1)->minutes();
        SystemHealthService::beat();
        $this->assertFalse($health->queueWorker()['ok']);

        // Reverb: a TCP connect to its port.
        $this->assertNull($health->reverb(), 'not judged when the site does not broadcast through Reverb');
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        config(['broadcasting.default' => 'reverb', 'reverb.servers.reverb.host' => '0.0.0.0', 'reverb.servers.reverb.port' => $port]);
        $this->assertTrue($health->reverb());
        fclose($server);
        $this->assertFalse($health->reverb());

        config(['operations.health_token' => 'monitor-token']);
        $this->getJson('/health/ping', ['X-Health-Token' => 'monitor-token'])->assertStatus(503)
            ->assertJson(['ok' => false, 'scheduler' => true, 'queue' => false, 'reverb' => false]);
        $this->artisan('itrike:health-alerts')->assertSuccessful();
        $this->assertContains('[iPasada] Background job workers have stopped', $subjects());
        $this->assertContains('[iPasada] Live updates (Reverb) are down', $subjects());
    }

    public function test_web_traffic_notices_a_stopped_scheduler(): void
    {
        config(['mail.default' => 'array', 'operations.alerts.email' => 'ops@example.test', 'operations.alerts.always' => true]);
        $count = fn () => collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())
            ->filter(fn ($m) => $m->getOriginalMessage()->getSubject() === '[iPasada] Scheduled tasks have stopped')->count();
        SystemHealthService::beat();

        $this->get('/login')->assertOk();
        $this->assertSame(0, $count(), 'running: no alert');

        $this->travel(SystemHealthService::SCHEDULER_STALE_MINUTES + 3)->minutes();
        Cache::forget('health:scheduler-watch');
        $this->get('/login');
        $this->assertSame(1, $count(), 'stopped: the next request after the check window alerts');

        $this->get('/login');
        $this->assertSame(1, $count(), 'checked at most every 5 minutes');
    }

    public function test_errors_and_problems_are_emailed_once_per_window(): void
    {
        config(['mail.default' => 'array']);
        Cache::flush();
        $sent = fn () => app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();

        AlertService::exception(new \RuntimeException('Off'));
        $this->assertCount(0, $sent()); // no ALERT_EMAIL, so nothing is sent

        config(['operations.alerts.email' => 'ops@example.ph', 'operations.alerts.always' => true]);
        $e = new \RuntimeException('Database went away');
        AlertService::exception($e);
        AlertService::exception($e); // same error within the hour: not sent again
        $this->assertTrue(AlertService::problem('sms-low', 'SMS credits are low', '12 left'));
        $this->assertFalse(AlertService::problem('sms-low', 'SMS credits are low', '12 left'));
        $this->artisan('itrike:health-alerts')->assertSuccessful(); // no backup yet

        $subjects = collect($sent())->map(fn ($m) => $m->getOriginalMessage()->getSubject())->all();
        $this->assertSame(['[iPasada] Error: RuntimeException: Database went away', '[iPasada] SMS credits are low', '[iPasada] Backups are not running'], $subjects);
        $this->assertSame('ops@example.ph', $sent()[0]->getOriginalMessage()->getTo()[0]->getAddress());
    }

    public function test_security_headers(): void
    {
        $this->get('/login')->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_deploying_keeps_the_settings_an_admin_changed(): void
    {
        SystemConfiguration::where('key', 'STANDARD_PASSENGER_CAPACITY')->update(['value' => '4', 'description' => 'old text']);
        DB::table('system_configurations')->where('key', 'ERRAND_MAX_BUDGET')->delete();

        $this->seed(SystemConfigurationSeeder::class);   // deploy.sh runs this on every deploy

        $capacity = SystemConfiguration::where('key', 'STANDARD_PASSENGER_CAPACITY')->first();
        $this->assertSame('4', $capacity->value, 'an admin value stays');
        $this->assertNotSame('old text', $capacity->description, 'descriptions are refreshed');
        $this->assertSame('1000', SystemConfiguration::where('key', 'ERRAND_MAX_BUDGET')->value('value'), 'missing settings are added');
    }

    public function test_staging_follows_the_production_rules(): void
    {
        $this->app['env'] = 'staging';
        config(['app.debug' => true, 'operations.alerts.email' => 'ops@example.test']);

        $items = collect(app(GoLiveChecklist::class)->items())->keyBy('label');
        $this->assertSame('warn', $items['Production mode']['status']);
        $this->assertSame('fail', $items['Error details hidden']['status']);
        $this->assertTrue(AlertService::enabled());

        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security');
    }

    public function test_staging_only_texts_the_allowed_numbers(): void
    {
        $this->app['env'] = 'staging';
        $sms = fn () => collect(app(GoLiveChecklist::class)->items())->firstWhere('label', 'Texts only to testers');
        $this->assertSame('fail', $sms()['status']);
        $this->assertTrue(SmsService::mayText('+639171234567'));

        config(['services.semaphore.allowed_numbers' => '0917 123 4567, +639181112222']);
        $this->assertSame('ok', $sms()['status']);
        $this->assertTrue(SmsService::mayText('+639171234567'));
        $this->assertTrue(SmsService::mayText('09181112222'));
        $this->assertFalse(SmsService::mayText('+639990000000'));

        $this->app['env'] = 'production';
        $this->assertNull($sms());
    }
}
