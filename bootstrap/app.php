<?php

use App\Http\Middleware\EnsureDriverIsApproved;
use App\Http\Middleware\EnsureLguScope;
use App\Http\Middleware\EnsureStaffArea;
use App\Http\Middleware\EnsureTodaScope;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\RecordAppVersion;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustProxies;
use App\Http\Middleware\WatchScheduler;
use App\Services\AlertService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies as BaseTrustProxies;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Private-channel auth for Sanctum token clients (mobile): POST /api/broadcasting/auth
    // (the web portal's session-based /broadcasting/auth is registered in routes/web.php)
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => EnsureUserHasRole::class,
            'toda.scope' => EnsureTodaScope::class,
            'driver.approved' => EnsureDriverIsApproved::class,
            'staff.area' => EnsureStaffArea::class,
            'lgu.scope' => EnsureLguScope::class,
        ]);

        // Behind a load balancer or Cloudflare, so HTTPS and client IPs are seen correctly. Reads
        // TRUSTED_PROXIES from config per request; env() here runs before .env is loaded (VULN-011).
        $middleware->replace(BaseTrustProxies::class, TrustProxies::class);
        $middleware->append(SecurityHeaders::class);
        // Phase 32.5: after each response, notice a stopped scheduler (it cannot report itself).
        $middleware->append(WatchScheduler::class);
        // Phase 32.6: count the app versions phones run (App releases page).
        $middleware->api(append: [RecordAppVersion::class]);

        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Emails ALERT_EMAIL about unhandled errors in production (once per hour per error).
        $exceptions->report(fn (Throwable $e) => AlertService::exception($e));

        // Sends unhandled errors, including queue jobs and scheduled commands, to Sentry when
        // SENTRY_LARAVEL_DSN is set (Phase 32.2). Personal data is stripped first (SentryScrub).
        Integration::handles($exceptions);

        // A unique index caught a duplicate that slipped past validation (e.g. two
        // endorsements at once): answer 422 like a validation error, not 500.
        $exceptions->render(function (UniqueConstraintViolationException $e, Request $request) {
            if (! $request->expectsJson()) {
                return null;
            }

            [$field, $message] = str_contains($e->getMessage(), 'unique_active_body_per_toda')
                ? ['body_number', 'This body number is already assigned to another active driver in this TODA.']
                : ['record', 'This conflicts with an existing record. Refresh and try again.'];

            return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
        });
    })->create();
