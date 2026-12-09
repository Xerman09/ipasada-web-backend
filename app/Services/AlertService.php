<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Emails the operator (ALERT_EMAIL) when something breaks: an unhandled error, or a health
 * problem (backups stale, jobs failing, SMS credits low, a breach notice due). The same problem is
 * emailed at most once per ALERT_THROTTLE_MINUTES. Never throws: an alert must not cause an error.
 */
class AlertService
{
    public static function enabled(): bool
    {
        return (bool) config('operations.alerts.email') && (app()->environment('production', 'staging') || config('operations.alerts.always'));
    }

    /** An unhandled exception, reported from bootstrap/app.php. Personal data never leaves: no request input. */
    public static function exception(Throwable $e): void
    {
        if (! self::enabled()) {
            return;
        }
        $key = 'error:'.sha1(get_class($e).'|'.$e->getFile().'|'.$e->getLine());
        $where = Str::after($e->getFile(), base_path().DIRECTORY_SEPARATOR).':'.$e->getLine();
        $url = rescue(fn () => app()->runningInConsole() ? 'console' : request()->method().' '.request()->path(), 'unknown', false);

        self::send($key, 'Error: '.class_basename($e).': '.Str::limit($e->getMessage(), 90),
            "An error happened in iPasada.\n\nWhat: ".get_class($e)."\nMessage: ".Str::limit($e->getMessage(), 500)
            ."\nWhere: {$where}\nRequest: {$url}\nWhen: ".now()->toDateTimeString()
            ."\n\nThe full details are in storage/logs. You get this once per hour per error.");
    }

    /** A health problem by key, e.g. "backup-stale". */
    public static function problem(string $key, string $subject, string $body): bool
    {
        return self::enabled() && self::send('problem:'.$key, $subject, $body."\n\nOpen System health in the portal for details.");
    }

    private static function send(string $key, string $subject, string $body): bool
    {
        return (bool) rescue(function () use ($key, $subject, $body) {
            // add() is atomic: only the first report in the window sends an email.
            if (! Cache::add('alert:'.$key, now()->toIso8601String(), now()->addMinutes(max(1, config('operations.alerts.throttle_minutes'))))) {
                return false;
            }
            Mail::raw($body, fn ($m) => $m->to(config('operations.alerts.email'))->subject('[iPasada] '.$subject));

            return true;
        }, false, false);
    }
}
