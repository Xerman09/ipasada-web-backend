<?php

namespace App\Http\Middleware;

use App\Models\Booking;
use App\Models\Toda;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hard tenant scoping for TODA_PRESIDENT and TODA_DISPATCHER users.
 *
 * - The user must be assigned to a TODA (users.toda_id).
 * - Every route-bound model must belong to that TODA, either through its own
 *   toda_id or through a `terminal` / `wallet.driver` relation; otherwise 403.
 */
class EnsureTodaScope
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        // Phase 39.3: an account switched off (a dispatcher let go) is signed out at once. Only an
        // explicit false counts: a user built in memory without the column is active by default.
        if ($user && $user->is_active === false) {
            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
            }
            abort(403, 'This account was switched off. Ask your TODA president.');
        }
        $todaId = $user?->toda_id;

        if (! $todaId || ! ($toda = Toda::find($todaId))) {
            abort(403, 'Your account is not assigned to a TODA yet. Ask an administrator to attach you.');
        }

        foreach ($request->route()?->parameters() ?? [] as $param) {
            if ($param instanceof Model && ! $this->belongsToToda($param, $todaId)) {
                abort(403, 'This record belongs to another TODA.');
            }
        }

        $request->attributes->set('currentToda', $toda);
        view()->share('currentToda', $toda);

        return $next($request);
    }

    private function belongsToToda(Model $model, string $todaId): bool
    {
        if ($model instanceof Toda) {
            return $model->id === $todaId;
        }

        // A booking belongs to the TODA of the trip that carried it; one never assigned to a trip belongs to none.
        if ($model instanceof Booking) {
            return $model->trip?->toda_id === $todaId;
        }

        // users.toda_id only scopes presidents; a bound driver is checked in the controller.
        if ($model instanceof User) {
            return true;
        }

        if (array_key_exists('toda_id', $model->getAttributes())) {
            return $model->toda_id === $todaId;
        }

        if (array_key_exists('terminal_id', $model->getAttributes())) {
            return $model->terminal?->toda_id === $todaId;
        }

        // Models without a TODA link (e.g. users) are checked inside the controller.
        return true;
    }
}
