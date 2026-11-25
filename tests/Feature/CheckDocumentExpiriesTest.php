<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\PushNotificationService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class CheckDocumentExpiriesTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    /** @var list<array{user: string, title: string}> */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();

        $push = Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('send')->andReturnUsing(function (User $user, string $title) {
            $this->pushes[] = ['user' => $user->id, 'title' => $title];

            return true;
        });
        $this->app->instance(PushNotificationService::class, $push);
    }

    private function driver(string $status = 'APPROVED', ?string $licenseExpires = '+1 year'): User
    {
        $user = User::create([
            'full_name' => 'Driver '.++$this->n, 'phone_number' => '+6391700009'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => UserRole::DRIVER, 'fcm_token' => 'token-'.$this->n,
        ]);
        DriverProfile::create([
            'user_id' => $user->id, 'license_number' => 'LIC'.$this->n, 'verification_status' => $status,
            'license_expiration_date' => $licenseExpires ? now()->modify($licenseExpires)->toDateString() : null,
        ]);

        return $user;
    }

    private function vehicle(User $driver, string $mtopExpires = '+1 year', bool $active = true): Vehicle
    {
        return Vehicle::create([
            'driver_id' => $driver->id, 'plate_number' => 'PL'.$this->n.random_int(100, 999), 'mtop_number' => 'M'.$this->n,
            'mtop_expiration_date' => now()->modify($mtopExpires)->toDateString(), 'chassis_number' => 'C', 'engine_number' => 'E', 'is_active' => $active,
        ]);
    }

    private function document(User $driver, string $type, string $expires): void
    {
        DriverDocument::create([
            'driver_id' => $driver->id, 'document_type' => $type, 'file_path' => "drivers/{$driver->id}/{$type}.jpg",
            'expiration_date' => now()->modify($expires)->toDateString(),
        ]);
    }

    private function queue(User $driver, string $status = 'WAITING'): TerminalQueue
    {
        return TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $driver->id, 'queue_position' => $this->n, 'status' => $status]);
    }

    private function statusOf(User $driver): string
    {
        return $driver->driverProfile()->value('verification_status');
    }

    public function test_expired_license_marks_driver_expired_and_removes_them_from_the_queue(): void
    {
        $driver = $this->driver(licenseExpires: '-1 day');
        $slot = $this->queue($driver);

        $this->artisan('itrike:check-expiries')->expectsOutputToContain('1 driver(s) were suspended.')->assertSuccessful();

        $this->assertSame('EXPIRED', $this->statusOf($driver));
        $this->assertSame('SUSPENDED', $slot->fresh()->status);
        $this->assertDatabaseHas('queue_logs', ['driver_id' => $driver->id, 'terminal_id' => $this->terminal->id, 'event' => 'COMPLIANCE_SUSPENDED']);
        $this->assertDatabaseHas('system_activity_logs', ['model_id' => $driver->driverProfile->id, 'action' => 'updated']);
        $this->assertSame([['user' => $driver->id, 'title' => 'Your license has expired']], $this->pushes);
    }

    public function test_expired_mtop_or_document_suspends_the_driver(): void
    {
        $mtop = $this->driver();
        $this->vehicle($mtop, '-3 days');
        $nbi = $this->driver();
        $this->document($nbi, 'NBI_CLEARANCE', '-1 day');
        $ltoDoc = $this->driver();
        $this->document($ltoDoc, 'LTO_LICENSE', '-1 day');

        $this->artisan('itrike:check-expiries')->assertSuccessful();

        $this->assertSame('SUSPENDED', $this->statusOf($mtop));
        $this->assertSame('SUSPENDED', $this->statusOf($nbi));
        $this->assertSame('EXPIRED', $this->statusOf($ltoDoc));
        $this->assertCount(3, $this->pushes);
    }

    public function test_valid_renewed_inactive_and_non_approved_cases_are_left_alone(): void
    {
        $expiresToday = $this->driver(licenseExpires: 'today');           // valid through its printed date
        $renewed = $this->driver();
        $this->document($renewed, 'NBI_CLEARANCE', '-1 month');
        $this->document($renewed, 'NBI_CLEARANCE', '+11 months');         // the renewal clears the old copy
        $oldTrike = $this->driver();
        $this->vehicle($oldTrike, '-1 year', active: false);
        $this->document($oldTrike, 'PRE_SHIFT_SELFIE', '-1 day');          // not a compliance document
        $pending = $this->driver('SUBMITTED', '-1 day');                   // caught during vetting instead
        $onTrip = $this->driver(licenseExpires: '+1 year');
        $slot = $this->queue($onTrip, 'ON_TRIP');

        $this->artisan('itrike:check-expiries')->expectsOutputToContain('All approved drivers are compliant.')->assertSuccessful();

        foreach ([$expiresToday, $renewed, $oldTrike, $onTrip] as $driver) {
            $this->assertSame('APPROVED', $this->statusOf($driver));
        }
        $this->assertSame('SUBMITTED', $this->statusOf($pending));
        $this->assertSame('ON_TRIP', $slot->fresh()->status);
        $this->assertSame([], $this->pushes);
    }

    public function test_a_trip_in_progress_is_not_interrupted_but_waiting_slots_are_removed(): void
    {
        $driver = $this->driver(licenseExpires: '-1 day');
        $trip = $this->queue($driver, 'ON_TRIP');

        $this->artisan('itrike:check-expiries')->assertSuccessful();

        $this->assertSame('EXPIRED', $this->statusOf($driver));
        $this->assertSame('ON_TRIP', $trip->fresh()->status);
        $this->assertDatabaseCount('queue_logs', 0);
    }

    public function test_dry_run_changes_nothing_and_a_second_run_is_a_no_op(): void
    {
        $driver = $this->driver(licenseExpires: '-1 day');

        $this->artisan('itrike:check-expiries --dry-run')->expectsOutputToContain('1 driver(s) would be suspended.')->assertSuccessful();
        $this->assertSame('APPROVED', $this->statusOf($driver));
        $this->assertSame([], $this->pushes);

        $this->artisan('itrike:check-expiries')->assertSuccessful();
        $this->artisan('itrike:check-expiries')->expectsOutputToContain('All approved drivers are compliant.')->assertSuccessful();
        $this->assertCount(1, $this->pushes);
    }

    public function test_it_is_scheduled_daily_at_00_01_manila_time(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'itrike:check-expiries'));

        $this->assertNotNull($event);
        $this->assertSame('1 0 * * *', $event->expression);
        $this->assertSame('Asia/Manila', $event->timezone);
    }

    public function test_push_service_only_logs_without_fcm_config_and_drops_dead_tokens(): void
    {
        $this->app->forgetInstance(PushNotificationService::class);
        $this->app->offsetUnset(PushNotificationService::class);
        $user = $this->driver();
        $service = new PushNotificationService;

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test']),
            'fcm.googleapis.com/*' => Http::response(['error' => ['details' => [['errorCode' => 'UNREGISTERED']]]], 404),
        ]);
        $this->assertFalse($service->send($user, 'Hi', 'There'));
        Http::assertNothingSent();

        // With FCM configured, an UNREGISTERED token is cleared.
        // Windows PHP builds (XAMPP) need openssl.cnf passed explicitly to generate keys.
        $cnf = getenv('OPENSSL_CONF') ?: dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        $opts = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + (is_file($cnf) ? ['config' => $cnf] : []);
        openssl_pkey_export(openssl_pkey_new($opts), $pem, null, $opts);
        $path = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($path, json_encode(['client_email' => 'svc@example.iam.gserviceaccount.com', 'private_key' => $pem]));
        config(['services.fcm.project_id' => 'itrike-test', 'services.fcm.credentials' => $path]);

        $this->assertFalse($service->send($user, 'Hi', 'There', ['n' => 1]));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'projects/itrike-test/messages:send') && $r['message']['data'] === ['n' => '1']);
        $this->assertNull($user->fresh()->fcm_token);

        unlink($path);
    }
}
