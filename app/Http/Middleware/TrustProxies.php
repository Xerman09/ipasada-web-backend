<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Decides which servers in front of the app (Cloudflare, a load balancer) may tell us the
 * visitor's real IP and whether they used HTTPS. Read from config on every request, so the
 * TRUSTED_PROXIES line in .env works (and keeps working after `php artisan config:cache`).
 *
 * TRUSTED_PROXIES is a comma-separated list of IPs or ranges, and may include the word
 * "cloudflare" for Cloudflare's published ranges. "*" (trust whoever connects) is refused in
 * production: if the server can also be reached directly, anyone could then send a fake
 * X-Forwarded-For and dodge every per-IP limit (VULN-011).
 */
class TrustProxies extends Middleware
{
    /** Only the client IP, scheme and port; never X-Forwarded-Host or -Prefix (link and redirect spoofing). */
    protected $headers = Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO;

    private static bool $warned = false;

    protected function proxies()
    {
        $list = array_values(array_filter(array_map('trim', explode(',', (string) config('operations.trusted_proxies')))));

        if (in_array('*', $list, true)) {
            if (! app()->environment('production')) {
                return '*';
            }
            if (! self::$warned) {
                self::$warned = true;
                Log::warning('TRUSTED_PROXIES=* is ignored in production. List the proxy IPs, or use "cloudflare".');
            }
            $list = array_diff($list, ['*']);
        }

        $ips = [];
        foreach ($list as $entry) {
            array_push($ips, ...(strtolower($entry) === 'cloudflare' ? config('operations.cloudflare_ips', []) : [$entry]));
        }

        return $ips ?: null;
    }
}
