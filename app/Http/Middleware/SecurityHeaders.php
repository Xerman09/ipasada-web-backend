<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Basic browser protections on every response: no framing by other sites, no MIME sniffing, a
 * limited referrer, (over HTTPS in production) HSTS so browsers stay on HTTPS, and a Content
 * Security Policy that only lets the portal load scripts, styles, fonts and icons from this
 * server. Scripts never run from strings or from attributes: the portal uses Alpine's CSP build
 * (no 'unsafe-eval') and data-confirm / data-print / data-autosubmit instead of onclick="...".
 * Map tiles come from OpenStreetMap, and live updates connect to Reverb.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;
        $headers->set('X-Frame-Options', 'SAMEORIGIN', false);
        $headers->set('X-Content-Type-Options', 'nosniff', false);
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin', false);
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(self)', false);
        $mode = config('operations.csp', 'enforce');
        if (in_array($mode, ['enforce', 'report'], true) && ! $headers->has('Content-Security-Policy')) {
            $headers->set($mode === 'report' ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy', self::policy($request), false);
        }
        if ($request->isSecure() && app()->environment('production', 'staging')) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains', false);
        }

        return $response;
    }

    public static function policy(Request $request): string
    {
        $connect = ["'self'"];
        $reverb = config('broadcasting.connections.reverb.options');
        $host = ($reverb['host'] ?? null) ?: $request->getHost();
        $port = $reverb['port'] ?? null;
        foreach (['ws', 'wss'] as $scheme) {
            $connect[] = $scheme.'://'.$host.($port ? ':'.$port : '');
        }

        // `npm run dev`: the Vite dev server serves scripts and styles and pushes reloads.
        $dev = [];
        if (is_file(public_path('hot'))) {
            $hot = rtrim(trim((string) file_get_contents(public_path('hot'))), '/');
            $dev = [$hot, preg_replace('#^http#', 'ws', $hot)];
        }

        $src = fn (array $extra) => implode(' ', array_unique([...$extra, ...$dev]));

        return implode('; ', [
            "default-src 'self'",
            'script-src '.$src(["'self'"]),
            "script-src-attr 'none'",
            'style-src '.$src(["'self'", "'unsafe-inline'"]),
            "img-src 'self' data: blob: https://*.tile.openstreetmap.org",
            "font-src 'self' data:",
            'connect-src '.$src($connect),
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);
    }
}
