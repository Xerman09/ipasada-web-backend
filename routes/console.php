<?php

use App\Jobs\DetectRouteDeviationJob;
use App\Jobs\VerifyQueuedDriversGeofenceJob;
use App\Models\DataBreach;
use App\Services\AlertService;
use App\Services\AnnouncementService;
use App\Services\BackupService;
use App\Services\DataRetentionService;
use App\Services\DispatchService;
use App\Services\DriverConductService;
use App\Services\DriverLocationService;
use App\Services\FraudScanService;
use App\Services\GoLiveChecklist;
use App\Services\SystemHealthService;
use App\Services\TodaDocumentCheckService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Laravel 12 has no Console Kernel; schedules live here. Run `php artisan schedule:work` locally,
// or a cron entry `* * * * * php artisan schedule:run` on the server.
// Queue heartbeat and geofence watchdog (Task 4.3). Runs inline, so no queue worker is needed.
Schedule::call(fn () => app()->call([new VerifyQueuedDriversGeofenceJob, 'handle']))
    ->name('verify-queued-drivers-geofence')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Ride offers left unanswered for 20 seconds (Task 6.2). CheckDriverOfferTimeoutJob handles each
// offer on time when a queue worker runs; this sweep catches any it missed.
Schedule::call(fn () => app(DispatchService::class)->expireStaleOffers())
    ->name('expire-stale-ride-offers')
    ->everyTenSeconds()
    ->withoutOverlapping()
    ->onOneServer();

// Route deviation and long-stop warnings for active trips (Task 7.2).
Schedule::call(fn () => app()->call([new DetectRouteDeviationJob, 'handle']))
    ->name('detect-route-deviation')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Drop drivers who stopped sending GPS from the drivers:online index (Task 7.1).
Schedule::call(fn () => app(DriverLocationService::class)->pruneOffline())
    ->name('prune-offline-drivers')
    ->everyMinute()
    ->onOneServer();

// RA 10173: delete GPS track points older than 90 days, keeping SOS-linked trips (Task 7.3).
Schedule::command('itrike:purge-telemetry')
    ->dailyAt('02:30')
    ->timezone('Asia/Manila')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('itrike:check-expiries')
    ->dailyAt('00:01')
    ->timezone('Asia/Manila')
    ->withoutOverlapping()
    ->onOneServer();

// Push reminders 30 and 7 days before a driver's license, MTOP or NBI clearance expires.
// Push notifications for announcements that have started (AnnouncementService).
Schedule::call(fn () => app(AnnouncementService::class)->sendDuePushes())
    ->name('send-announcement-pushes')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// End time-limited conduct suspensions (DriverConductService).
Schedule::call(fn () => app(DriverConductService::class)->liftEnded())
    ->name('lift-ended-conduct-suspensions')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('itrike:remind-expiries')
    ->dailyAt('08:00')
    ->timezone('Asia/Manila')
    ->withoutOverlapping()
    ->onOneServer();

// Saves AI document check results of TODA applications once their half-price batch requests end.
Schedule::call(fn () => app(TodaDocumentCheckService::class)->collect())
    ->name('collect-toda-ai-checks')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->when(fn () => TodaDocumentCheckService::enabled());

// Fraud flags: shared phones, frequent driver–passenger pairs, faked GPS, repeated high-risk bookings.
Schedule::call(fn () => app(FraudScanService::class)->scan())
    ->name('fraud-scan')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Removes personal data past its retention period (Privacy page, RA 10173).
Schedule::call(fn () => app(DataRetentionService::class)->run())
    ->name('data-retention')
    ->dailyAt('03:00')
    ->timezone('Asia/Manila')
    ->withoutOverlapping()
    ->onOneServer();

// Heartbeat for the System health page: shows the scheduler is running.
Schedule::call(fn () => SystemHealthService::beat())
    ->name('health-heartbeat')
    ->everyMinute();

// Backups (Phase 11): the database and the private vault every night, a restore check weekly.
Artisan::command('itrike:backup', function (BackupService $backups) {
    $r = $backups->run();
    $this->info('Database: '.$r['database'].' ('.number_format($r['database_bytes'] / 1024, 1).' KB)');
    $this->info('Vault: '.($r['vault'] ? $r['vault'].' ('.number_format($r['vault_bytes'] / 1024, 1).' KB)' : 'not archived (empty or on S3)'));
    $this->info("Old backups removed: {$r['pruned']}");
})->purpose('Back up the database and the private document vault');

Artisan::command('itrike:backup:check', function (BackupService $backups) {
    $r = $backups->checkRestore();
    $this->info("Restored {$r['file']}: {$r['tables']} tables, ".number_format($r['rows']).' rows.');
    foreach ($r['mismatches'] as $m) {
        $this->error($m);
    }

    return $r['mismatches'] ? 1 : 0;
})->purpose('Restore the newest backup into a scratch database and compare it with the live one');

Schedule::command('itrike:backup')->dailyAt('02:00')->timezone('Asia/Manila')->withoutOverlapping()->onOneServer();
Schedule::command('itrike:backup:check')->weeklyOn(0, '03:30')->timezone('Asia/Manila')->withoutOverlapping()->onOneServer();

// Go-live checklist (Phase 11): run after every deploy.
Artisan::command('itrike:preflight', function (GoLiveChecklist $checklist) {
    $fails = 0;
    foreach ($checklist->items() as $i) {
        $mark = ['ok' => '<info>OK  </info>', 'warn' => '<comment>WARN</comment>', 'fail' => '<error>FAIL</error>'][$i['status']];
        $this->line("{$mark} {$i['group']} · {$i['label']}: {$i['detail']}");
        $fails += $i['status'] === 'fail' ? 1 : 0;
    }
    $this->newLine();
    $fails ? $this->error("{$fails} item(s) must be fixed before going live.") : $this->info('Ready to go live.');

    return $fails ? 1 : 0;
})->purpose('Check the settings and services production needs');

// Emails ALERT_EMAIL when backups are stale, jobs fail, SMS credits run low or a breach notice is due.
Artisan::command('itrike:health-alerts', function (SystemHealthService $health, GoLiveChecklist $checklist) {
    $last = $checklist->lastBackup();
    if (! $last || $last->lt(now()->subHours(config('operations.backups.stale_hours')))) {
        AlertService::problem('backup-stale', 'Backups are not running', 'The last good backup was '.($last ? $last->diffForHumans() : 'never').'.');
    }
    if (($failed = $health->failedJobCount()) > 0) {
        AlertService::problem('failed-jobs-'.$failed, "{$failed} background job(s) failed", 'Retry or remove them on the System health page.');
    }
    $credits = $health->smsCredits();
    if ($credits['credits'] !== null && $credits['credits'] < config('operations.sms_low_credits')) {
        AlertService::problem('sms-low', 'SMS credits are low', number_format($credits['credits']).' credits left. Sign-in codes and SOS texts stop when they run out.');
    }
    $owed = DataBreach::where('serious_harm_likely', true)->whereNull('npc_notified_at')->get();
    foreach ($owed as $b) {
        AlertService::problem('breach-'.$b->id, 'Breach notice due: '.$b->title, 'Notify the National Privacy Commission and the people affected by '.$b->notifyBy()->format('M j, Y g:i A').'.');
    }
})->purpose('Email the operator about health problems');

Schedule::command('itrike:health-alerts')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
