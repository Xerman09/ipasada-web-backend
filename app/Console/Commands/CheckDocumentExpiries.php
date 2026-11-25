<?php

namespace App\Console\Commands;

use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\QueueLog;
use App\Models\TerminalQueue;
use App\Models\Vehicle;
use App\Services\PushNotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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

    /** Document types a driver must keep current. Selfies and discount IDs are not compliance items. */
    public const COMPLIANCE_DOCUMENTS = ['LTO_LICENSE', 'NBI_CLEARANCE', 'MTOP_FRANCHISE', 'VEHICLE_OR', 'VEHICLE_CR', 'TODA_ENDORSEMENT'];

    private const LABELS = [
        'LTO_LICENSE' => 'driver\'s license',
        'NBI_CLEARANCE' => 'NBI clearance',
        'MTOP_FRANCHISE' => 'MTOP franchise',
        'VEHICLE_OR' => 'vehicle OR',
        'VEHICLE_CR' => 'vehicle CR',
        'TODA_ENDORSEMENT' => 'TODA endorsement',
    ];

    /** Queue slots a suspended driver must give up. A trip in progress (ON_TRIP) is left to finish. */
    private const LIVE_QUEUE_STATUSES = ['WAITING', 'OFFERED', 'OFFLINE'];

    public function handle(PushNotificationService $push): int
    {
        $today = Carbon::today();
        $dryRun = (bool) $this->option('dry-run');
        $affected = 0;

        DriverProfile::where('verification_status', 'APPROVED')->with('user')
            ->lazyById(200)
            ->each(function (DriverProfile $profile) use ($today, $dryRun, $push, &$affected) {
                if (! $profile->user) {
                    return;
                }

                [$licenseExpired, $reasons] = $this->findExpiredItems($profile, $today);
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

    /** @return array{0: bool, 1: list<string>} whether the license itself expired, and every expired item */
    private function findExpiredItems(DriverProfile $profile, Carbon $today): array
    {
        $reasons = [];
        $licenseExpired = false;

        if ($profile->license_expiration_date && $profile->license_expiration_date->lt($today)) {
            $licenseExpired = true;
            $reasons[] = 'driver\'s license expired on '.$profile->license_expiration_date->toDateString();
        }

        // A type counts as expired only when the newest copy has expired, so an uploaded renewal clears it.
        /** @var Collection<string, Carbon> $latestByType */
        $latestByType = DriverDocument::where('driver_id', $profile->user_id)
            ->whereIn('document_type', self::COMPLIANCE_DOCUMENTS)->whereNotNull('expiration_date')
            ->get(['document_type', 'expiration_date'])
            ->groupBy('document_type')->map(fn ($docs) => $docs->max('expiration_date'));

        foreach ($latestByType as $type => $expiresOn) {
            if ($expiresOn->gte($today) || ($type === 'LTO_LICENSE' && $licenseExpired)) {
                continue; // still valid, or the license is already reported from the profile
            }
            $licenseExpired = $licenseExpired || $type === 'LTO_LICENSE';
            $reasons[] = self::LABELS[$type].' expired on '.$expiresOn->toDateString();
        }

        Vehicle::where('driver_id', $profile->user_id)->where('is_active', true)
            ->whereDate('mtop_expiration_date', '<', $today)
            ->get(['plate_number', 'mtop_expiration_date'])
            ->each(function (Vehicle $v) use (&$reasons) {
                $reasons[] = "MTOP for {$v->plate_number} expired on ".$v->mtop_expiration_date->toDateString();
            });

        return [$licenseExpired, $reasons];
    }

    /** @param list<string> $reasons */
    private function suspend(DriverProfile $profile, string $status, array $reasons, PushNotificationService $push): void
    {
        $summary = 'Automatic compliance check: '.implode('; ', $reasons).'.';

        DB::transaction(function () use ($profile, $status, $summary) {
            // The AuditObserver records this change in system_activity_logs.
            $profile->update(['verification_status' => $status]);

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

        $push->send(
            $profile->user,
            $status === 'EXPIRED' ? 'Your license has expired' : 'Your account is on hold',
            'You can\'t take rides until you renew: '.implode('; ', $reasons).'. Upload the renewed documents in the app.',
            ['type' => 'COMPLIANCE_SUSPENDED', 'verification_status' => $status],
        );
    }
}
