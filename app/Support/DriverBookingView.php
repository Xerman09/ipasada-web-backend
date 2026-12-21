<?php

namespace App\Support;

use App\Models\Booking;
use App\Services\MaskedCallService;
use App\Services\NoShowService;

/**
 * How a passenger's booking looks to a driver (Task 7.3, RA 10173 data minimisation).
 *
 * During a ride, and for 24 hours after it is completed, the driver sees the passenger's
 * first name and the pickup and drop-off. After that the booking is anonymised: no
 * name, no addresses, no coordinates, only the area, fare and times. The data itself is
 * kept for the passenger and for admins; only the driver-facing view is reduced.
 */
final class DriverBookingView
{
    public const VISIBLE_HOURS = 24;

    public static function isAnonymised(Booking $booking): bool
    {
        $finishedAt = $booking->dropped_off_at ?? $booking->updated_at;

        return in_array($booking->status, ['COMPLETED', 'NO_SHOW', 'CANCELLED'], true)
            && $finishedAt !== null
            && $finishedAt->lt(now()->subHours(self::VISIBLE_HOURS));
    }

    public static function make(Booking $booking): array
    {
        $base = [
            'id' => $booking->id,
            'status' => $booking->status,
            'trip_type' => $booking->trip_type,
            // Phase 21: APP, or WALK_IN / HOTLINE / SMS for a rider without the app.
            'channel' => $booking->booking_channel ?? 'APP',
            'fare' => (float) $booking->calculated_fare,
            // Phase 45.7: what is already paid in the app, so the driver never collects it again in cash.
            'paid_in_app' => $booking->paidInApp(),
            'cash_due' => $booking->errand?->amountDue($booking) ?? round(max(0, (float) $booking->calculated_fare - $booking->paidInApp()), 2),
            'has_baggage' => (bool) $booking->has_baggage,
            // Phase 27: help the passenger asked for, as short labels for the driver.
            'assistance' => Assistance::forDriver($booking->assistance),
            'pickup_note' => $booking->pickup_note,
            // Phase 39.4: the driver enters the fare at drop-off (GET fare-limit gives the most).
            'fare_at_dropoff' => (bool) $booking->fare_at_dropoff && $booking->fare_set_at === null,
            // Phase 39.5: the masked Call button (also for a rider who booked by text).
            'can_call' => MaskedCallService::enabled() && in_array($booking->status, MaskedCallService::STATUSES, true),
            'boarded_at' => $booking->boarded_at?->toIso8601String(),
            'dropped_off_at' => $booking->dropped_off_at?->toIso8601String(),
            'area' => $booking->origin_municipality,
        ];
        // Phase 24: what to buy or carry, and the photos taken so far.
        $errand = $booking->errand;

        if (self::isAnonymised($booking)) {
            return $base + ['errand' => $errand?->toApi($booking, true), 'anonymised' => true, 'passenger' => ['name' => 'Passenger'], 'pickup' => null, 'dropoff' => null];
        }

        // A rider booked by a dispatcher is shown by the name the dispatcher typed.
        $name = ($booking->booking_channel ?? 'APP') === 'APP' ? $booking->passenger?->full_name : $booking->contact_name;
        $first = trim(strtok((string) $name, ' ') ?: '');

        return $base + [
            'errand' => $errand?->toApi($booking),
            'anonymised' => false,
            'passenger' => ['name' => $first !== '' ? $first : 'Passenger'],
            // The 5-minute boarding wait (Task 6.4): the no-show button opens at wait_ends_at.
            'driver_arrived_at' => $booking->driver_arrived_at?->toIso8601String(),
            'wait_ends_at' => $booking->driver_arrived_at?->copy()->addSeconds(NoShowService::WAIT_SECONDS)->toIso8601String(),
            'pickup' => ['latitude' => $booking->pickup_location->latitude, 'longitude' => $booking->pickup_location->longitude, 'address' => $booking->pickup_address],
            'dropoff' => ['latitude' => $booking->dropoff_location->latitude, 'longitude' => $booking->dropoff_location->longitude, 'address' => $booking->dropoff_address],
        ];
    }
}
