<?php

/*
 * Running iPasada in production: backups, alerts and HTTPS. See docs/DEPLOY.md.
 */
return [

    'backups' => [
        // Filesystem disk the backups are written to ("local" = storage/app/private/backups).
        'disk' => env('BACKUP_DISK', 'local'),
        'path' => env('BACKUP_PATH', 'backups'),
        // A second disk on another machine (normally "backups_offsite", see config/filesystems.php).
        // Every backup is copied there, and the weekly restore check reads the copy, so the copy is
        // proven to work. Empty: no copy.
        'copy_disk' => env('BACKUP_COPY_DISK'),
        // Days of daily backups to keep.
        'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),
        // Hours after which the last good backup counts as too old (health page, alerts).
        'stale_hours' => (int) env('BACKUP_STALE_HOURS', 26),
    ],

    'alerts' => [
        // Where error and health alerts are emailed. Empty turns alerts off.
        'email' => env('ALERT_EMAIL'),
        // Minutes before the same error or problem is emailed again.
        'throttle_minutes' => (int) env('ALERT_THROTTLE_MINUTES', 60),
        // Email alerts outside production too (for trying them out).
        'always' => (bool) env('ALERT_ALWAYS', false),
    ],

    /*
     * In-person TODA cash-ins (VULN-006): the most a driver can receive, and the most one TODA
     * President can credit in total, over any 24 hours. One cash-in is ₱20 to ₱5,000.
     */
    'toda_cash_in' => [
        'driver_daily_limit' => (float) env('TODA_CASH_IN_DRIVER_DAILY_LIMIT', 10000),
        'president_daily_limit' => (float) env('TODA_CASH_IN_PRESIDENT_DAILY_LIMIT', 50000),
    ],

    // SMS credits below this count as low (health page, alerts).
    'sms_low_credits' => (int) env('SMS_LOW_CREDITS', 500),

    // Comma-separated proxy IPs in front of the app (a load balancer); "*" trusts all.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    /*
     * Content Security Policy for the portal: "enforce" (default), "report" (browsers only report
     * what would be blocked) or "off". Scripts, fonts and icons all come from this server.
     */
    'csp' => env('CSP_MODE', 'enforce'),
];
