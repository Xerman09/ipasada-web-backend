<?php

namespace App\Services;

use App\Events\TripStatusChanged;
use App\Jobs\SendRidePushJob;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\User;
use App\Support\Text;

/**
 * Pushes for a ride in progress, so a driver or passenger whose app is closed still hears about it.
 * The apps' live updates (Reverb) only arrive while the app is open.
 *
 * They go through the queue: these run inside the driver's and passenger's own requests, which must
 * not wait for Google. They are not copied to the notifications inbox, where a finished ride's
 * steps would only be clutter. Riders booked by a dispatcher or by text have no app and get a text.
 *
 * A driver is never told that their passenger pressed SOS: they may be who the passenger fears.
 */
class RidePushService
{
    /** The offer, for as long as the driver still has to answer it. */
    public function offer(DispatchLog $offer): void
    {
        $driver = $offer->driver;
        $booking = $offer->booking;
        if (! $driver || ! $booking) {
            return;
        }
        $title = match ($booking->errand?->kind) {
            'PABILI' => Text::for($driver, 'New pabili · {fare}', ['fare' => self::peso($booking->calculated_fare)]),
            'PADALA' => Text::for($driver, 'New padala · {fare}', ['fare' => self::peso($booking->calculated_fare)]),
            default => Text::for($driver, 'New ride · {fare}', ['fare' => self::peso($booking->calculated_fare)]),
        };
        $this->queue($driver, $title, Text::for($driver, 'Pick up at {pickup}. Open the app now to answer.', ['pickup' => $booking->pickup_address ?: 'the terminal']),
            ['type' => 'RIDE_OFFER', 'offer_id' => $offer->id],
            ['channel' => PushNotificationService::CHANNEL_OFFERS, 'tag' => 'ride-offer'], $offer->id);
    }

    /** Someone was added to the driver's shared ride. */
    public function joined(Booking $booking, string $driverId): void
    {
        $driver = User::find($driverId);
        if (! $driver) {
            return;
        }
        $this->queue($driver, Text::for($driver, 'Another passenger joined your ride'),
            Text::for($driver, 'Pick up at {pickup}.', ['pickup' => $booking->pickup_address ?: 'the terminal']),
            ['type' => 'TRIP_JOINED', 'booking_id' => $booking->id], ['channel' => PushNotificationService::CHANNEL_RIDES, 'ttl' => 600]);
    }

    /** A ride the driver took in advance has started: it is now their current trip. */
    public function bookedRideStarted(Booking $booking, User $driver): void
    {
        $this->queue($driver, Text::for($driver, 'Your booked ride starts now'),
            Text::for($driver, 'Pick up at {pickup}.', ['pickup' => $booking->pickup_address ?: 'the pickup point']),
            ['type' => 'TRIP_JOINED', 'booking_id' => $booking->id], ['channel' => PushNotificationService::CHANNEL_RIDES, 'ttl' => 900]);
    }

    public function accepted(Booking $booking): void
    {
        $booking->loadMissing('trip.driver', 'trip.vehicle');
        $name = strtok((string) $booking->trip?->driver?->full_name, ' ');
        $plate = $booking->trip?->vehicle?->plate_number;
        $this->passenger($booking, fn (User $p) => [
            Text::for($p, 'Your driver is on the way'),
            $name && $plate
                ? Text::for($p, '{name} is coming to pick you up. Plate {plate}.', ['name' => $name, 'plate' => $plate])
                : Text::for($p, 'Open the app to see where they are.'),
        ], 900);
    }

    public function arrived(Booking $booking): void
    {
        $minutes = (int) (TripStatusChanged::WAIT_SECONDS / 60);
        $this->passenger($booking, fn (User $p) => $booking->errand
            ? [Text::for($p, 'Your driver is at the pick-up'), Text::for($p, 'We will tell you when your {errand} is picked up.', ['errand' => strtolower($booking->errand->kind)])]
            : [Text::for($p, 'Your driver is here'), Text::for($p, 'Please go to the pick-up point within {minutes} minutes.', ['minutes' => $minutes])],
            TripStatusChanged::WAIT_SECONDS);
    }

    public function droppedOff(Booking $booking): void
    {
        $errand = $booking->errand;
        $due = self::peso((float) $booking->calculated_fare + (float) ($errand?->item_cost ?? 0));
        $this->passenger($booking, fn (User $p) => [
            Text::for($p, match ($errand?->kind) {
                'PABILI' => Text::msg('Your pabili was delivered'),
                'PADALA' => Text::msg('Your padala was delivered'),
                default => Text::msg('Your ride is finished'),
            }),
            Text::for($p, 'Total: {amount}. Open the app to rate your driver.', ['amount' => $due]),
        ]);
    }

    public function noShow(Booking $booking): void
    {
        $this->passenger($booking, fn (User $p) => [
            Text::for($p, 'Your ride was cancelled'),
            Text::for($p, 'The driver waited at the pick-up point and marked you as not there.'),
        ]);
    }

    /** Nobody took the ride. Not sent when the passenger cancelled it themselves. */
    public function noDriver(Booking $booking): void
    {
        $this->passenger($booking, fn (User $p) => [
            Text::for($p, 'No tricycle found'),
            Text::for($p, 'No driver could take your ride. Please book again in a few minutes.'),
        ]);
    }

    /** @param  callable(User): array{0: string, 1: string}  $text */
    private function passenger(Booking $booking, callable $text, int $ttl = 3600): void
    {
        $passenger = $booking->contact_phone ? null : $booking->passenger;
        if (! $passenger) {
            return;
        }
        [$title, $body] = $text($passenger);
        // One tag per ride: each step replaces the one before it on the phone.
        $this->queue($passenger, $title, $body, ['type' => 'RIDE_UPDATE', 'booking_id' => $booking->id],
            ['channel' => PushNotificationService::CHANNEL_RIDES, 'ttl' => $ttl, 'tag' => 'ride-'.$booking->id]);
    }

    private function queue(User $user, string $title, string $body, array $data, array $options, ?string $offerId = null): void
    {
        if ($user->fcm_token) {
            SendRidePushJob::dispatch($user->id, $title, $body, $data, $options, $offerId)->afterCommit();
        }
    }

    private static function peso(mixed $amount): string
    {
        return '₱'.number_format((float) $amount, 2);
    }
}
