<?php

namespace App\Http\Middleware;

use App\Services\AppInstallService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Phase 32.6: counts app versions in use, after the response has gone out. */
class RecordAppVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        app(AppInstallService::class)->record($request);
    }
}
