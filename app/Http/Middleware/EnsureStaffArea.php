<?php

namespace App\Http\Middleware;

use App\Support\StaffAccess;
use App\Support\TownScope;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 403 when an admin's staff role (support, finance, compliance, marketing) does not cover this page,
 * or when the record in the URL belongs to a town the admin is not assigned to.
 */
class EnsureStaffArea
{
    /** Pages only an admin who covers every town may open. */
    private const ALL_TOWNS_ONLY = ['admin.towns.create', 'admin.towns.store'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $name = (string) $request->route()?->getName();
        abort_unless(StaffAccess::allows($user, $name), 403, 'Your staff role does not include this page.');

        if (TownScope::limited($user)) {
            abort_if(in_array($name, self::ALL_TOWNS_ONLY, true), 403, 'Only an admin who covers every town can add a town.');
            foreach ($request->route()?->parameters() ?? [] as $param) {
                if ($param instanceof Model && ! TownScope::allowsModel($user, $param)) {
                    abort(403, 'This record belongs to a town you are not assigned to.');
                }
            }
        }

        return $next($request);
    }
}
