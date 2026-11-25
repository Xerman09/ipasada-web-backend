<?php

namespace App\Policies;

use App\Models\Booking;
use App\Models\User;

class BookingPolicy
{
    /** The passenger, the assigned driver, admins, and the president of the trip's TODA. */
    public function view(User $user, Booking $booking): bool
    {
        return $user->id === $booking->passenger_id
            || $this->isAssignedDriver($user, $booking)
            || $user->isAdmin()
            || $user->presidesOver($booking->trip?->toda_id);
    }

    /** Passengers who are not suspended for no-shows or unpaid penalties. */
    public function create(User $user): bool
    {
        $profile = $user->passengerProfile;

        return $user->hasRole('PASSENGER') && $profile && ! $profile->is_suspended;
    }

    /** The passenger may cancel before boarding. */
    public function cancel(User $user, Booking $booking): bool
    {
        return $user->id === $booking->passenger_id && in_array($booking->status, ['PENDING', 'ACCEPTED'], true);
    }

    /** Boarding PIN check, no-show and completion are the assigned driver's actions. */
    public function operate(User $user, Booking $booking): bool
    {
        return $this->isAssignedDriver($user, $booking) && in_array($booking->status, ['ACCEPTED', 'BOARDED'], true);
    }

    private function isAssignedDriver(User $user, Booking $booking): bool
    {
        return $booking->trip !== null && $booking->trip->driver_id === $user->id;
    }
}
