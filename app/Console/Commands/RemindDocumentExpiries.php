<?php

namespace App\Console\Commands;

use App\Models\DriverProfile;
use App\Services\DriverComplianceService;
use App\Services\PushNotificationService;
use App\Support\Text;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Daily reminder before a driver's papers expire: a push notification exactly 30 and 7 days
 * before the license, MTOP or NBI clearance expiry, so they can renew in time. Scheduled in
 * routes/console.php. Running it twice on the same day sends nothing new.
 */
class RemindDocumentExpiries extends Command
{
    protected $signature = 'itrike:remind-expiries {--dry-run : List reminders without sending them}';

    protected $description = 'Remind approved drivers 30 and 7 days before a paper expires';

    public const DAYS_BEFORE = [30, 7];

    public function handle(DriverComplianceService $compliance, PushNotificationService $push): int
    {
        $today = Carbon::today();
        $dryRun = (bool) $this->option('dry-run');
        $sent = 0;

        DriverProfile::where('verification_status', 'APPROVED')->with('user')->lazyById(200)
            ->each(function (DriverProfile $profile) use ($compliance, $push, $today, $dryRun, &$sent) {
                if (! $profile->user) {
                    return;
                }
                foreach ($compliance->expiryDates($profile) as $type => $expiresOn) {
                    $days = (int) $today->diffInDays($expiresOn->copy()->startOfDay(), false);
                    if (! in_array($days, self::DAYS_BEFORE, true) || ! in_array($type, DriverComplianceService::RENEWABLE, true)) {
                        continue;
                    }
                    $label = DriverComplianceService::LABELS[$type];
                    $this->line(sprintf('%s%s: %s expires in %d days', $dryRun ? '[dry run] ' : '', $profile->user->full_name, $label, $days));
                    if (! $dryRun) {
                        $push->send($profile->user, Text::for($profile->user, 'Your {label} expires in {days} days', ['label' => $label, 'days' => $days]),
                            Text::for($profile->user, 'Renew it, then send the new copy from Account → Documents so you can keep driving.'),
                            ['type' => 'DOCUMENT_EXPIRING', 'document_type' => $type, 'days' => (string) $days]);
                    }
                    $sent++;
                }
            });

        $this->info($sent === 0 ? 'No reminders due today.' : "{$sent} reminder(s) ".($dryRun ? 'would be sent.' : 'sent.'));

        return self::SUCCESS;
    }
}
