<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Usage: ->middleware('driver.approved') on driver-only API routes (queue, dispatch, trips).
 * 403 unless the user is a DRIVER whose driver_profiles.verification_status is APPROVED.
 */
class EnsureDriverIsApproved
{
    private const MESSAGES = [
        'DRAFT' => 'Finish your driver application to start taking rides.',
        'SUBMITTED' => 'Your application is waiting for your TODA president to review it.',
        'ENDORSED_BY_TODA' => 'Your application is waiting for final approval from iTrike.',
        'REJECTED' => 'Your application was not approved. Check your documents and apply again.',
        'SUSPENDED' => 'Your driver account is on hold. Check Account → Conduct notices and Documents, or contact your TODA or iPasada support.',
        'EXPIRED' => 'Your license or permits have expired. Upload renewed documents to keep driving.',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user?->hasRole(UserRole::DRIVER)) {
            abort(403, 'Only driver accounts can do this.');
        }

        $status = $user->driverProfile?->verification_status ?? 'DRAFT';
        if ($status !== 'APPROVED') {
            abort(403, self::MESSAGES[$status] ?? 'Your driver account is not approved yet.');
        }

        return $next($request);
    }
}
