<?php

namespace App\Http\Middleware;

use App\Support\StaffAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 403 when an admin's staff role (support, finance, compliance, marketing) does not cover this page. */
class EnsureStaffArea
{
    public function handle(Request $request, Closure $next): Response
    {
        $name = (string) $request->route()?->getName();
        abort_unless(StaffAccess::allows($request->user(), $name), 403, 'Your staff role does not include this page.');

        return $next($request);
    }
}
