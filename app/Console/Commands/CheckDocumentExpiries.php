<?php

namespace App\Console\Commands;

use App\Models\DriverProfile;
use App\Models\QueueLog;
use App\Models\TerminalQueue;
use App\Services\DriverComplianceService;
use App\Services\PushNotificationService;
use App\Support\Text;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Nightly compliance sweep (Task 2.5), scheduled at 00:01 in routes/console.php.
 *
 * An approved driver whose license has expired becomes EXPIRED; one whose vehicle
 * MTOP or another compliance document has expired becomes SUSPENDED. Either way the
 * driver leaves every terminal queue, each removal goes to queue_logs, and the driver
 * gets a push notification. A document is valid through its printed expiry date.
 */
class CheckDocumentExpiries extends Command
{
    protected $signature = 'itrike:check-expiries {--dry-run : List affected drivers without changing anything}';

    protected $description = 'Suspend approved drivers whose license, MTOP or compliance documents have expired';

    /** Document types a driver must keep current (kept here for callers of this constant). */
    public const COMPLIANCE_DOCUMENTS = DriverComplianceService::COMPLIANCE_DOCUMENTS;

    /** Queue slots a suspended driver must give up. A trip in progress (ON_TRIP) is left to finish. */
    private const LIVE_QUEUE_STATUSES = ['WAITING', 'OFFERED', 'OFFLINE'];

    public function handle(PushNotificationService $push, DriverComplianceService $compliance): int
    {
        $today = Carbon::today();
        $dryRun = (bool) $this->option('dry-run');
        $affected = 0;

        DriverProfile::where('verification_status', 'APPROVED')->with('user')
            ->lazyById(200)
            ->each(function (DriverProfile $profile) use ($today, $dryRun, $push, $compliance, &$affected) {
                if (! $profile->user) {
                    return;
                }

                [$licenseExpired, $reasons] = $compliance->expiredItems($profile, $today);
                if ($reasons === []) {
                    return;
                }

                $affected++;
                $status = $licenseExpired ? 'EXPIRED' : 'SUSPENDED';
                $this->line(sprintf('%s %s (%s): %s', $dryRun ? '[dry run]' : $status, $profile->user->full_name, $profile->user->phone_number, implode('; ', $reasons)));

                if (! $dryRun) {
                    $this->suspend($profile, $status, $reasons, $push);
                }
            });

        $this->info($affected === 0 ? 'All approved drivers are compliant.' : "{$affected} driver(s) ".($dryRun ? 'would be' : 'were').' suspended.');

        return self::SUCCESS;
    }

    /** @param list<string> $reasons */
    private function suspend(DriverProfile $profile, string $status, array $reasons, PushNotificationService $push): void
    {
        $summary = 'Automatic compliance check: '.implode('; ', $reasons).'.';

        DB::transaction(function () use ($profile, $status, $summary) {
            // The AuditObserver records this change in system_activity_logs.
            // compliance_hold lets an approved renewal lift this hold later (DriverComplianceService).
            $profile->update(['verification_status' => $status, 'compliance_hold' => true]);

            TerminalQueue::where('driver_id', $profile->user_id)->whereIn('status', self::LIVE_QUEUE_STATUSES)
                ->get()
                ->each(function (TerminalQueue $slot) use ($profile, $summary) {
                    $slot->update(['status' => 'SUSPENDED']);
                    QueueLog::create([
                        'terminal_id' => $slot->terminal_id,
                        'driver_id' => $profile->user_id,
                        'event' => 'COMPLIANCE_SUSPENDED',
                        'notes' => $summary,
                    ]);
                });
        });

        $user = $profile->user;
        // Each reason reads "<paper> expired on <date>" (DriverComplianceService::expiredItems).
        $said = array_map(fn (string $r) => preg_match('/^(.+) expired on (\S+)$/', $r, $m)
            ? Text::for($user, '{label} expired on {date}', ['label' => $m[1], 'date' => $m[2]]) : $r, $reasons);
        $push->send(
            $user,
            Text::for($user, $status === 'EXPIRED' ? 'Your license has expired' : 'Your account is on hold'),
            Text::for($user, 'You can\'t take rides until you renew: {reasons}. Send the renewed paper from Account → Documents in the app.', ['reasons' => implode('; ', $said)]),
            ['type' => 'COMPLIANCE_SUSPENDED', 'verification_status' => $status],
        );
    }
}
