<?php

namespace App\Events;

use App\Models\DispatchLog;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A ride offer for one driver, on private-driver.{driverId}. The boarding PIN is never included. */
class DispatchOfferSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public const OFFER_SECONDS = 20;

    public function __construct(public DispatchLog $offer) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('driver.'.$this->offer->driver_id)];
    }

    public function broadcastAs(): string
    {
        return 'DispatchOfferSent';
    }

    public function broadcastWith(): array
    {
        $b = $this->offer->booking;

        return [
            'offer_id' => $this->offer->id,
            'booking_id' => $b->id,
            'trip_type' => $b->trip_type,
            'pickup' => ['latitude' => $b->pickup_location->latitude, 'longitude' => $b->pickup_location->longitude, 'address' => $b->pickup_address],
            'dropoff' => ['latitude' => $b->dropoff_location->latitude, 'longitude' => $b->dropoff_location->longitude, 'address' => $b->dropoff_address],
            'fare' => (float) $b->calculated_fare,
            'has_baggage' => (bool) $b->has_baggage,
            'expires_in' => self::OFFER_SECONDS,
            'offered_at' => $this->offer->offered_at?->toIso8601String(),
        ];
    }

    public static function safeDispatch(DispatchLog $offer): void
    {
        rescue(fn () => broadcast(new static($offer)), report: true);
    }
}
