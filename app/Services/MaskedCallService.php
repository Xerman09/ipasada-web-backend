<?php

namespace App\Services;

use App\Contracts\CallBridge;
use App\Models\Booking;
use App\Models\Trip;
use App\Models\User;

/**
 * Phase 39.5: the Call button in both apps. The server connects the passenger and the driver
 * through a call provider (CALLS_DRIVER: log or twilio), so neither learns the other's number.
 * Off when CALLS_DRIVER is blank. Calls are allowed while the ride is on (ACCEPTED or BOARDED),
 * also for a rider who booked by text, who has no app but has a phone.
 */
class MaskedCallService
{
    public const STATUSES = ['ACCEPTED', 'BOARDED'];

    public function __construct(private readonly ActivityLoggerService $logger) {}

    public static function enabled(): bool
    {
        return (string) config('services.calls.driver') !== '';
    }

    public function canCall(Booking $booking): bool
    {
        return self::enabled() && $booking->trip_id !== null && in_array($booking->status, self::STATUSES, true);
    }

    /**
     * Rings $user and connects them to the other side of the ride.
     *
     * @return array{ok: bool, message: string}
     */
    public function call(Booking $booking, User $user): array
    {
        $driverId = Trip::whereKey($booking->trip_id)->value('driver_id');
        $isDriver = $driverId === $user->id;
        $other = $isDriver
            ? (($booking->booking_channel ?? 'APP') === 'APP' ? User::whereKey($booking->passenger_id)->value('phone_number') : $booking->contact_phone)
            : User::whereKey($driverId)->value('phone_number');
        if (! $user->phone_number || ! $other) {
            return ['ok' => false, 'message' => 'There is no phone number to call. Use the chat instead.'];
        }

        $result = app(CallBridge::class)->connect($user->phone_number, $other);
        $this->logger->log($result['ok'] ? 'masked_call_placed' : 'masked_call_failed', $booking, null, [
            'by' => $isDriver ? 'DRIVER' : 'PASSENGER', 'call_id' => $result['call_id'], 'error' => $result['error'],
        ]);

        return $result['ok']
            ? ['ok' => true, 'message' => 'Your phone will ring now. Answer it to be connected. Your number stays hidden.']
            : ['ok' => false, 'message' => 'The call could not be placed. Try again, or use the chat.'];
    }
}
