<?php

namespace App\Policies;

use App\Models\DriverProfile;
use App\Models\User;

class DriverProfilePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->hasRole('TODA_PRESIDENT');
    }

    /** The driver, admins, and the president of a TODA the driver applied to or belongs to. */
    public function view(User $user, DriverProfile $profile): bool
    {
        return $user->id === $profile->user_id
            || $user->isAdmin()
            || $user->presidesOverDriver($profile->user);
    }

    /** Drivers edit their own application only while it is a draft or after a rejection. */
    public function update(User $user, DriverProfile $profile): bool
    {
        return $user->id === $profile->user_id && in_array($profile->verification_status, ['DRAFT', 'REJECTED'], true);
    }

    /** TODA vetting (endorse or reject) of a submitted application. */
    public function vet(User $user, DriverProfile $profile): bool
    {
        return $profile->verification_status === 'SUBMITTED'
            && ($user->isAdmin() || $user->presidesOverDriver($profile->user));
    }

    /** Final approval after the TODA endorsement. */
    public function approve(User $user, DriverProfile $profile): bool
    {
        return $user->isAdmin() && $profile->verification_status === 'ENDORSED_BY_TODA';
    }

    public function suspend(User $user, DriverProfile $profile): bool
    {
        return $user->isAdmin() && $profile->verification_status === 'APPROVED';
    }
}
