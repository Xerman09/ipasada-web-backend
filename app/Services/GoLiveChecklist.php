<?php

namespace App\Services;

use App\Models\SystemActivityLog;
use Illuminate\Support\Carbon;

/**
 * The go-live checklist: settings and services production needs, each with a plain-language fix.
 * Shown on the System health page and printed by `php artisan itrike:preflight` after a deploy.
 * Status: ok, warn (works but should be fixed) or fail (breaks something users need).
 */
class GoLiveChecklist
{
    public function __construct(private SystemHealthService $health) {}

    /** @return list<array{group: string, label: string, status: string, detail: string}> */
    public function items(): array
    {
        // Staging is held to production's rules, except that it is not production.
        $prod = app()->environment('production', 'staging');
        $https = str_starts_with((string) config('app.url'), 'https://');
        $scheduler = $this->health->scheduler();
        $backup = $this->lastBackup();
        $restore = SystemActivityLog::whereIn('action', ['backup_restore_checked', 'backup_restore_check_failed'])->latest()->first();
        $credits = $this->health->smsCredits();
        $staleHours = (int) config('operations.backups.stale_hours');

        $env = $this->envFileAccess();
        $staging = app()->environment('staging');
        $smsLimited = (string) config('services.semaphore.allowed_numbers') !== '';

        $items = [
            ['App', 'Production mode', app()->isProduction() ? 'ok' : 'warn', app()->isProduction() ? 'APP_ENV is production.' : 'APP_ENV is '.app()->environment().'. Set APP_ENV=production on the server.'],
            ['App', 'Error details hidden', config('app.debug') ? ($prod ? 'fail' : 'warn') : 'ok', config('app.debug') ? 'APP_DEBUG is on, so errors show code and settings to visitors. Set APP_DEBUG=false.' : 'APP_DEBUG is off.'],
            ['App', 'HTTPS address', $https ? 'ok' : ($prod ? 'fail' : 'warn'), $https ? 'APP_URL uses https.' : 'APP_URL is '.config('app.url').'. Use the https:// address, so links and cookies are secure.'],
            ['App', 'Settings file private', $env === 'private' ? 'ok' : ($env === 'open' ? ($prod ? 'fail' : 'warn') : 'warn'), match ($env) {
                'private' => 'Only the owner and the web server group can read .env.',
                'open' => 'Every user on the server can read .env (passwords and keys). Run: chmod 640 .env',
                default => 'Could not check who can read .env on this system.',
            }],
            ['App', 'Secure cookies', config('session.secure') ? 'ok' : ($prod ? 'fail' : 'warn'), config('session.secure') ? 'Sign-in cookies are only sent over HTTPS.' : 'Set SESSION_SECURE_COOKIE=true once HTTPS works.'],

            ['Background work', 'Scheduled tasks', $scheduler['ok'] ? 'ok' : 'fail', $scheduler['ok'] ? 'Ran '.$scheduler['last_run']->diffForHumans().'.' : 'Not running. Add the cron line from docs/DEPLOY.md.'],
            ['Background work', 'Queue', config('queue.default') === 'sync' ? 'warn' : 'ok', 'Jobs go to the '.config('queue.default').' queue; a Supervisor worker must run (docs/DEPLOY.md).'],
            ['Background work', 'Live updates (Reverb)', config('broadcasting.default') === 'reverb' && config('broadcasting.connections.reverb.key') ? 'ok' : 'warn', 'Live maps and trip tracking need the Reverb server running (docs/DEPLOY.md).'],

            ['Backups', 'Last backup', $backup && $backup->gt(now()->subHours($staleHours)) ? 'ok' : 'fail', $backup ? 'Made '.$backup->diffForHumans().'.' : 'None yet. Run php artisan itrike:backup, and keep the scheduler running.'],
            ['Backups', 'Restore check', ! $restore ? 'warn' : ($restore->action === 'backup_restore_checked' ? 'ok' : 'fail'), ! $restore ? 'Never checked. Run php artisan itrike:backup:check.' : ($restore->action === 'backup_restore_checked' ? 'Last backup restored cleanly '.$restore->created_at->diffForHumans().'.' : 'The last restore check found problems. See the audit trail.')],
            ['Backups', 'Off-server copy', ...$this->offServerCopy($prod)],

            ['Services', 'SMS (Semaphore)', ! $credits['configured'] ? ($prod ? 'fail' : 'warn') : ($credits['credits'] === null ? 'warn' : ($credits['credits'] < config('operations.sms_low_credits') ? 'warn' : 'ok')),
                ! $credits['configured'] ? 'SEMAPHORE_API_KEY is empty: sign-in codes and SOS texts are not sent.' : ($credits['credits'] === null ? 'Key set, but the credit balance could not be read.' : number_format($credits['credits']).' credits left.')],
            ...($staging ? [['Services', 'Texts only to testers', $smsLimited ? 'ok' : 'fail', $smsLimited
                ? 'Staging only texts the numbers in SMS_ALLOWED_NUMBERS.'
                : 'Set SMS_ALLOWED_NUMBERS to the testers\' numbers, so staging can never text a real passenger.']] : []),
            ['Services', 'Push notifications (FCM)', PushNotificationService::isConfigured() ? 'ok' : ($prod ? 'fail' : 'warn'), PushNotificationService::isConfigured()
                ? 'FCM project and credentials are set.'
                : 'FCM_PROJECT_ID is empty, or FCM_CREDENTIALS is not a service-account file the site can read: phones get no notifications.'],
            ['Services', 'Email', in_array(config('mail.default'), ['log', 'array'], true) ? 'warn' : 'ok', in_array(config('mail.default'), ['log', 'array'], true) ? 'MAIL_MAILER is '.config('mail.default').': emails are not sent.' : 'Mail goes through '.config('mail.default').'.'],
            ['Services', 'Error alerts', config('operations.alerts.email') ? 'ok' : 'warn', config('operations.alerts.email') ? 'Errors are emailed to '.config('operations.alerts.email').'.' : 'Set ALERT_EMAIL to get an email when something breaks.'],
            ['Services', 'Payment webhooks', config('services.payments.gcash.webhook_secret') || config('services.payments.maya.webhook_secret') ? 'ok' : 'warn', 'GCash and Maya confirmations need GCASH_WEBHOOK_SECRET / MAYA_WEBHOOK_SECRET (only when a gateway is set up).'],
            ['Services', 'Document vault', config('filesystems.disks.private_vault.driver') === 's3' ? 'ok' : 'warn', config('filesystems.disks.private_vault.driver') === 's3' ? 'Driver papers and IDs are on S3.' : 'Driver papers and IDs are on this server\'s disk; they are in the nightly backup.'],
        ];

        return array_map(fn ($i) => ['group' => $i[0], 'label' => $i[1], 'status' => $i[2], 'detail' => $i[3]], $items);
    }

    /** @return array{0: string, 1: string} status and detail */
    private function offServerCopy(bool $live): array
    {
        $copy = BackupService::copyDisk();
        if (! $copy) {
            return config('operations.backups.disk') === 'local'
                ? [$live ? 'fail' : 'warn', 'Backups stay on this server and are lost with it. Set BACKUP_COPY_DISK=backups_offsite and the BACKUP_S3_* values (docs/DEPLOY.md).']
                : ['ok', 'Backups go straight to the '.config('operations.backups.disk').' disk.'];
        }
        $last = SystemActivityLog::where('action', 'backup_completed')->latest()->first();
        if ($last && ($last->new_values['copy_error'] ?? null)) {
            return ['fail', "The last backup could not be copied to {$copy}: ".$last->new_values['copy_error']];
        }

        return ['ok', "Every backup is copied to the {$copy} disk, and the restore check reads that copy."];
    }

    /** "private" (no access for other users), "open" (others can read it) or "unknown" (Windows, no file). */
    private function envFileAccess(): string
    {
        $file = app()->environmentFilePath();
        if (DIRECTORY_SEPARATOR === '\\' || ! is_file($file)) {
            return 'unknown';
        }

        return (fileperms($file) & 0o007) === 0 ? 'private' : 'open';
    }

    public function lastBackup(): ?Carbon
    {
        return SystemActivityLog::where('action', 'backup_completed')->latest()->value('created_at');
    }
}
