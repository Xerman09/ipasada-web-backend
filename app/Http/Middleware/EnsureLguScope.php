<?php

namespace App\Http\Middleware;

use App\Models\Toda;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 25: the town an LGU page covers. An LGU account is fixed to its own municipality
 * (users.lgu_municipality) and can only read; an admin previewing these pages picks a town.
 * Shares $currentTown and $towns with the views.
 */
class EnsureLguScope
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($request->isMethodSafe(), 403, 'The town view is read-only.');

        $towns = Toda::query()->distinct()->orderBy('lgu_municipality')->pluck('lgu_municipality')->filter()->values();

        if ($user->hasRole('LGU')) {
            $town = $user->lgu_municipality;
            abort_unless($town, 403, 'Your account is not assigned to a town yet. Ask an administrator to set it.');
        } else {
            $asked = $request->query('town');
            if (is_string($asked) && $towns->contains($asked)) {
                $request->session()->put('lgu.town', $asked);
            }
            $town = $request->session()->get('lgu.town');
            $town = $towns->contains($town) ? $town : $towns->first();
            abort_unless($town, 404, 'No TODA has a town set yet.');
        }

        $request->attributes->set('currentTown', $town);
        view()->share('currentTown', $town);
        view()->share('towns', $user->hasRole('LGU') ? collect([$town]) : $towns);

        return $next($request);
    }
}
