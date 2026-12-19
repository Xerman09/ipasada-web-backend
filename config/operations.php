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

    /*
     * VULN-024: an uptime monitor that sends this in the X-Health-Token header gets the per-service
     * breakdown from /health/ping. Everyone else gets only {"ok": true|false}. Empty: nobody does.
     */
    'health_token' => env('HEALTH_TOKEN'),

    // SMS credits below this count as low (health page, alerts).
    'sms_low_credits' => (int) env('SMS_LOW_CREDITS', 500),

    /*
     * Servers in front of the app that may pass on the visitor's real IP (App\Http\Middleware\
     * TrustProxies): comma-separated IPs or ranges, and/or "cloudflare". Empty when nginx faces
     * the internet itself. "*" is refused in production (VULN-011).
     */
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // Cloudflare's published ranges (copied 2026-12-19 from https://www.cloudflare.com/ips/; recheck before going live).
    'cloudflare_ips' => [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ],

    /*
     * Content Security Policy for the portal: "enforce" (default), "report" (browsers only report
     * what would be blocked) or "off". Scripts, fonts and icons all come from this server.
     */
    'csp' => env('CSP_MODE', 'enforce'),
];
