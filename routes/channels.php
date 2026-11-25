<?php

use App\Models\Terminal;
use App\Models\Trip;
use Illuminate\Support\Facades\Broadcast;

/*
 | Laravel adds the "private-" prefix itself: 'terminal.{id}' is private-terminal.{id}.
 */

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});

Broadcast::channel('terminal.{terminalId}', function ($user, $terminalId) {
    if ($user->hasRole('SUPER_ADMIN', 'ADMIN', 'DRIVER')) {
        return true;
    }

    // TODA presidents only see terminals of their own TODA.
    return $user->hasRole('TODA_PRESIDENT')
        && Terminal::where('id', $terminalId)->where('toda_id', $user->toda_id)->exists();
});

Broadcast::channel('driver.{driverId}', function ($user, $driverId) {
    return $user->id === $driverId || $user->hasRole('SUPER_ADMIN', 'ADMIN');
});

Broadcast::channel('trip.{tripId}', function ($user, $tripId) {
    $trip = Trip::find($tripId);

    return $trip && ($user->id === $trip->driver_id || $trip->bookings()->where('passenger_id', $user->id)->exists());
});

Broadcast::channel('command-center', function ($user) {
    return $user->hasRole('SUPER_ADMIN', 'ADMIN');
});
