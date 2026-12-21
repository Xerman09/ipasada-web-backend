<?php

use App\Enums\UserRole;
use App\Jobs\DetectRouteDeviationJob;
use App\Jobs\QueueHeartbeatJob;
use App\Jobs\VerifyQueuedDriversGeofenceJob;
use App\Models\DataBreach;
use App\Models\LegalDocument;
use App\Models\PassengerProfile;
use App\Models\User;
use App\Services\AchievementService;
use App\Services\AdAnalyticsService;
use App\Services\AdBillingService;
use App\Services\AlertService;
use App\Services\AnnouncementService;
use App\Services\AppInstallService;
use App\Services\BackupService;
use App\Services\ComplaintService;
use App\Services\DataRetentionService;
use App\Services\DispatchService;
use App\Services\DispatchStatsService;
use App\Services\DriverConductService;
use App\Services\DriverLocationService;
use App\Services\DriverPayoutService;
use App\Services\FraudScanService;
use App\Services\GoLiveChecklist;
use App\Services\LegalContentService;
use App\Services\PitakaService;
use App\Services\RewardService;
use App\Services\ScheduledRideService;
use App\Services\SystemHealthService;
use App\Services\TodaDocumentCheckService;
use App\Services\VehicleCareService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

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

// Phase 33.6: match yesterday's GCash / Maya payments at the gateway with rides and top-ups.
Schedule::command('itrike:payments:match')->dailyAt('06:10')->timezone('Asia/Manila')->withoutOverlapping()->onOneServer();

// Phase 45.8: Monday's list of what drivers are owed for last week. Runs daily so a Monday the
// server was down is caught up; a week is only listed once.
Artisan::command('itrike:payouts:prepare', function (DriverPayoutService $payouts) {
    $list = $payouts->prepare();
    $this->info($list ? "List for {$list->period()}: {$list->lines()->count()} drivers." : 'No new list to make.');
})->purpose('Make the weekly driver payout list');
Schedule::command('itrike:payouts:prepare')->dailyAt('05:00')->timezone('Asia/Manila')->withoutOverlapping()->onOneServer();

// Phase 45.10: every Pitaka against its own history, top-ups that never arrived, and unusual use.
Artisan::command('itrike:pitaka:check {--date= : The day to check, YYYY-MM-DD (default yesterday)}', function (PitakaService $pitaka) {
    $day = $this->option('date') ? Carbon::parse($this->option('date'), 'Asia/Manila') : now('Asia/Manila')->subDay();
    $done = $pitaka->checkBooks($day);
    $this->info("{$done['wallets']} wallets checked; {$done['issues']} to review.");
})->purpose('Check Pitaka balances and top-ups, and flag unusual use');
Schedule::command('itrike:pitaka:check')->dailyAt('06:20')->timezone('Asia/Manila')->withoutOverlapping()->onOneServer();

// Phase 32.6: forget phones not seen for 90 days.
Schedule::call(fn () => app(AppInstallService::class)->prune())->name('app-installs-prune')->dailyAt('03:40');

// Phase 32.5: a queue worker running this proves the workers are alive.
Schedule::job(new QueueHeartbeatJob)->name('queue-heartbeat')->everyMinute();

// Backups (Phase 11): the database and the private vault every night, a restore check weekly.
Artisan::command('itrike:backup', function (BackupService $backups) {
    $r = $backups->run();
    $this->info('Database: '.$r['database'].' ('.number_format($r['database_bytes'] / 1024, 1).' KB)');
    $this->info('Vault: '.($r['vault'] ? $r['vault'].' ('.number_format($r['vault_bytes'] / 1024, 1).' KB)' : 'not archived (empty or on S3)'));
    $this->info("Old backups removed: {$r['pruned']}");
    if ($r['copied_to']) {
        $this->info("Copied off the server to: {$r['copied_to']}");
    } elseif ($r['copy_error']) {
        $this->error("Not copied off the server: {$r['copy_error']}");
    }
})->purpose('Back up the database and the private document vault');

Artisan::command('itrike:backup:check', function (BackupService $backups) {
    $r = $backups->checkRestore();
    $this->info("Restored {$r['file']} from the {$r['disk']} disk: {$r['tables']} tables, ".number_format($r['rows']).' rows.');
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
    // Phase 32.5: background work that stopped while the site itself still answers.
    $worker = $health->queueWorker();
    if ($worker['ok'] === false) {
        AlertService::problem('queue-stopped', 'Background job workers have stopped',
            'No queue worker has run a job since '.($worker['last_run']?->diffForHumans() ?? 'the scheduler started').'. '
            .'Ride offers do not time out, texts and pushes are not sent. Check the ipasada-worker processes in Supervisor.');
    }
    if ($health->reverb() === false) {
        AlertService::problem('reverb-down', 'Live updates (Reverb) are down',
            'The Reverb server is not taking connections. The apps fall back to polling, so rides still work, but more slowly. '
            .'Check the ipasada-reverb process in Supervisor.');
    }
    // Phase 32.4: too many rides with no driver, or offers timing out, in a town in the last hour.
    foreach (app(DispatchStatsService::class)->alerts() as $alert) {
        AlertService::problem($alert['key'], $alert['subject'], $alert['body']);
    }
})->purpose('Email the operator about health problems');

Schedule::command('itrike:health-alerts')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();

/* ---------- Ad analytics (Phase 14) ---------- */

Artisan::command('itrike:ads:rollup {--days=3 : How many days back to rebuild}', function (AdAnalyticsService $analytics) {
    $days = max(1, (int) $this->option('days'));
    for ($back = $days - 1; $back >= 0; $back--) {
        $analytics->rollupDay(today()->subDays($back));
    }
    Cache::forever(AdAnalyticsService::LAST_ROLLUP_KEY, now()->toIso8601String());
    $this->info("Ad counts rebuilt for the last {$days} day(s).");
})->purpose('Roll up ad views, taps and hides into daily counts');

// Phase 33.8: on the 1st, invoice advertisers for the month before (after rebuilding its last days).
Artisan::command('itrike:ads:invoice {--period= : The month, YYYY-MM (default last month)}', function (AdBillingService $billing, AdAnalyticsService $analytics) {
    $period = (string) ($this->option('period') ?: now()->subMonthNoOverflow()->format('Y-m'));
    $end = Carbon::createFromFormat('Y-m-d', $period.'-01')->endOfMonth();
    for ($d = 0; $d < 3; $d++) {
        $analytics->rollupDay($end->copy()->subDays($d));   // late events for the month's last days
    }
    $made = $billing->generate($period);
    $this->info(count($made)." invoice(s) made for {$period}.");
})->purpose('Make the monthly advertiser invoices');
Schedule::command('itrike:ads:invoice')->monthlyOn(1, '07:00')->timezone('Asia/Manila')->withoutOverlapping()->onOneServer();

// Hourly: phones send events up to 48 hours late, so the last three days are rebuilt each time.
Schedule::command('itrike:ads:rollup')->hourlyAt(5)->withoutOverlapping()->onOneServer();

Artisan::command('itrike:ads:privacy-draft', function (LegalContentService $legal) {
    $current = $legal->current('PRIVACY_POLICY');
    if (! $current) {
        $this->error('There is no published Privacy Policy to start from.');

        return 1;
    }
    if (LegalDocument::where('doc', 'PRIVACY_POLICY')->where('status', 'DRAFT')->exists()) {
        $this->warn('A Privacy Policy draft already exists. Open Terms and privacy in the portal to edit it.');

        return 1;
    }
    if (collect($current->sections)->contains(fn ($s) => str_contains($s['heading'], 'Ads in the app'))) {
        $this->info('The published Privacy Policy already has the ads section.');

        return 0;
    }

    $ads = ['heading' => 'Ads in the app', 'body' => [
        '• iPasada shows a few ads from local businesses, labelled “Sponsored”. They never show during a trip, on the SOS screen, at sign-up, when you pay, or on this policy.',
        '• To pick an ad we use the spot in the app, your area (the TODA or town of your location, rounded to about 100 m) and how often you saw that ad today. We do not use your name, rides, contacts or ID, and we never sell your data to advertisers.',
        '• We record when an ad is shown, tapped or hidden on your phone. Advertisers only get totals, for example 1,200 views and 40 taps. They never learn who you are, your number or where you were.',
        '• These records are kept for 90 days. After that only daily totals remain.',
        '• Turn off “Promos and news” in Settings to see just one small ad, on the Ride tab. Tapping an ad opens the advertiser’s own website or phone number, which follow their own privacy rules.',
    ]];
    // Insert before "How long we keep it" and renumber the headings.
    $sections = collect($current->sections)->map(fn ($s) => ['heading' => preg_replace('/^\d+\.\s*/', '', $s['heading']), 'body' => $s['body']])->values();
    $at = $sections->search(fn ($s) => str_starts_with(strtolower($s['heading']), 'how long')) ?: 3;
    $sections->splice($at, 0, [$ads]);
    $sections = $sections->values()->map(fn ($s, $i) => ['heading' => ($i + 1).'. '.$s['heading'], 'body' => $s['body']])->all();

    $parts = explode('.', $current->version);
    $parts[count($parts) - 1] = (string) ((int) end($parts) + 1);
    $draft = LegalDocument::create([
        'doc' => 'PRIVACY_POLICY', 'version' => implode('.', $parts), 'title' => $current->title,
        'effective_on' => today()->toDateString(), 'intro' => $current->intro, 'sections' => $sections, 'status' => 'DRAFT',
        'change_summary' => 'Adds a section on ads: what is used to pick them, what advertisers see, and how long ad records are kept.',
    ]);
    $this->info("Draft Privacy Policy {$draft->version} saved with an \"Ads in the app\" section. Review it under System → Terms and privacy, then publish it (asking passengers to accept again is your call).");

    return 0;
})->purpose('Draft a Privacy Policy version with a section on ads');

/* ---------- Load testing (Phase 18) ---------- */

Artisan::command('itrike:loadtest:tokens {count=200 : How many test passengers} {--file=loadtest/tokens.txt}', function () {
    if (app()->isProduction()) {
        $this->error('Refused: this makes test accounts. Run it on a staging copy, never in production.');

        return 1;
    }
    $count = max(1, min(2000, (int) $this->argument('count')));
    $phones = array_map(fn ($i) => '+63999'.str_pad((string) $i, 7, '0', STR_PAD_LEFT), range(1, $count));
    // 0999 is a real prefix: never hand out a token for someone else's account. Checked first, so
    // nothing is made when one of the numbers is taken.
    $taken = User::withoutGlobalScopes()->whereIn('phone_number', $phones)->where('full_name', 'not like', 'Load Test %')->pluck('phone_number');
    if ($taken->isNotEmpty()) {
        $this->error('These numbers belong to real accounts, so nothing was made: '.$taken->implode(', '));

        return 1;
    }
    $tokens = [];
    foreach ($phones as $n => $phone) {
        $i = $n + 1;
        /** @var User $user */
        $user = User::withTrashedRecords()->firstOrCreate(['phone_number' => $phone], [
            'full_name' => "Load Test {$i}", 'first_name' => 'Load', 'last_name' => "Test {$i}",
            'password' => Str::random(32), 'role' => UserRole::PASSENGER, 'phone_verified_at' => now(),
        ]);
        if ($user->isTrashedRecord()) {
            $user->restoreRecord();   // removed by an earlier itrike:loadtest:cleanup
        }
        PassengerProfile::firstOrCreate(['user_id' => $user->id], ['kyc_tier' => 'TIER_2_VERIFIED']);
        $tokens[] = $user->createToken('loadtest')->plainTextToken;
    }
    file_put_contents(base_path($this->option('file')), implode("\n", $tokens)."\n");
    $this->info("{$count} test passengers (+63999…) and tokens written to {$this->option('file')}. Remove them afterwards: php artisan itrike:loadtest:cleanup");

    return 0;
})->purpose('Make test passengers and API tokens for the k6 load test (not in production)');

// Only the accounts itrike:loadtest:tokens made: a +63999 number AND the "Load Test" name. 0999 is
// a real network prefix, so the number alone is not enough.
Artisan::command('itrike:loadtest:cleanup {--file=loadtest/tokens.txt}', function () {
    if (app()->isProduction()) {
        $this->error('Refused: load test accounts are never made in production.');

        return 1;
    }
    $users = User::where('phone_number', 'like', '+63999%')->where('full_name', 'like', 'Load Test %')->get();
    foreach ($users as $user) {
        $user->tokens()->delete();
        $user->delete();
    }
    @unlink(base_path($this->option('file')));
    $this->info("{$users->count()} load test passengers removed and their tokens revoked.");

    return 0;
})->purpose('Remove the load test passengers and revoke their tokens');

// Signed-in app tokens expire (SANCTUM_EXPIRATION); expired ones are removed nightly.
// Phase 38.5: reward points older than REWARD_POINTS_EXPIRY_MONTHS expire; a reminder 30 days before.
Artisan::command('itrike:rewards:expire-points', function (RewardService $rewards) {
    $done = $rewards->runPointsExpiry();
    $this->info("{$done['expired']} points expired; {$done['reminded']} passengers reminded.");
})->purpose('Expire old reward points and remind passengers before they expire');
Schedule::command('itrike:rewards:expire-points')->dailyAt('06:30')->timezone('Asia/Manila')->withoutOverlapping()->onOneServer();

// Phase 42: badges about time, badges for earlier rides, and rewards waiting for a new month's
// budget. In the morning, so no one gets a push at night.
Artisan::command('itrike:achievements:check', function (AchievementService $achievements) {
    $done = $achievements->runDaily();
    $this->info("{$done['checked']} people checked; {$done['earned']} badges earned; {$done['paid']} waiting rewards paid.");
})->purpose('Give badges that are due and pay rewards that were waiting');
Schedule::command('itrike:achievements:check')->dailyAt('09:00')->timezone('Asia/Manila')->withoutOverlapping()->onOneServer();

Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('03:15')->timezone('Asia/Manila')->onOneServer();

/* ---------- Book ahead and regular rides (Phase 20) ---------- */

// Repeat rides are booked 2 days ahead, reminders go 30 minutes before, and each ride becomes a
// normal booking 10 minutes before pickup.
Schedule::call(fn () => app(ScheduledRideService::class)->tick())
    ->name('scheduled-rides')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Phase 26: support deadlines: reminders before, takeover or a flag after.
Schedule::call(fn () => app(ComplaintService::class)->tick())
    ->name('support-deadlines')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Phase 22: maintenance reminders from the rider app's Tricycle care screen, once each morning.
Schedule::call(fn () => app(VehicleCareService::class)->sendReminders())
    ->name('vehicle-care-reminders')
    ->dailyAt('07:00')
    ->timezone('Asia/Manila')
    ->withoutOverlapping()
    ->onOneServer();
