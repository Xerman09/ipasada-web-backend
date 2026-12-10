<?php

namespace App\Http\Middleware;

use App\Services\SystemHealthService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 32.5: a stopped scheduler cannot send its own alert, so web and API traffic checks its
 * heartbeat after the response has gone out (at most every 5 minutes; see watchScheduler()).
 */
class WatchScheduler
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        SystemHealthService::watchScheduler();
    }
}
