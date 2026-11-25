<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Vehicle;

class VehiclePolicy
{
    /** The owner, admins, and the president of the owner's TODA. */
    public function view(User $user, Vehicle $vehicle): bool
    {
        return $user->id === $vehicle->driver_id
            || $user->isAdmin()
            || $user->presidesOverDriver($vehicle->driver);
    }

    public function create(User $user): bool
    {
        return $user->hasRole('DRIVER');
    }

    public function update(User $user, Vehicle $vehicle): bool
    {
        return $user->id === $vehicle->driver_id || $user->isAdmin();
    }

    public function delete(User $user, Vehicle $vehicle): bool
    {
        return $user->id === $vehicle->driver_id || $user->isAdmin();
    }
}
