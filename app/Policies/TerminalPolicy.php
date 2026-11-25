<?php

namespace App\Policies;

use App\Models\Terminal;
use App\Models\User;

class TerminalPolicy
{
    /** Every signed-in user may list terminals (apps show them on the map). */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /** Active terminals are public to app users; inactive ones only to admins and the TODA's president. */
    public function view(User $user, Terminal $terminal): bool
    {
        return $terminal->is_active || $this->manageQueue($user, $terminal);
    }

    /** Geofence and location changes are admin-only. */
    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, Terminal $terminal): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, Terminal $terminal): bool
    {
        return $user->isAdmin();
    }

    /** Reorder or remove drivers in the terminal's live queue. */
    public function manageQueue(User $user, Terminal $terminal): bool
    {
        return $user->isAdmin() || $user->presidesOver($terminal->toda_id);
    }
}
