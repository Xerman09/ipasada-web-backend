<?php

use App\Jobs\DetectRouteDeviationJob;
use App\Jobs\VerifyQueuedDriversGeofenceJob;
use App\Services\AnnouncementService;
use App\Services\DataRetentionService;
use App\Services\DispatchService;
use App\Services\DriverConductService;
use App\Services\DriverLocationService;
use App\Services\FraudScanService;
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
