<?php

namespace App\Policies;

use App\Models\Toda;
use App\Models\User;

class TodaPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    /** Admins, the TODA's own president, and drivers who belong to it. */
    public function view(User $user, Toda $toda): bool
    {
        return $user->isAdmin()
            || $user->presidesOver($toda->id)
            || $user->todaMemberships()->where('toda_id', $toda->id)->where('is_active', true)->exists();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, Toda $toda): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, Toda $toda): bool
    {
        return $user->isAdmin();
    }

    /** Day-to-day operations: queue, fares, QR posters, wallet cash-in, driver vetting. */
    public function manage(User $user, Toda $toda): bool
    {
        return $user->isAdmin() || $user->presidesOver($toda->id);
    }
}
