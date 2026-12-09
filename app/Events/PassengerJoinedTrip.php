<?php

namespace App\Events;

use App\Models\Booking;
use App\Support\SafeBroadcast;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A pooled passenger was added to the driver's trip (WERIDE / WERIDE_SHARED), on private-driver.{driverId}. */
class PassengerJoinedTrip implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public Booking $booking, public string $driverId, public int $passengerCount) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('driver.'.$this->driverId)];
    }

    public function broadcastAs(): string
    {
        return 'PassengerJoinedTrip';
    }

    public function broadcastWith(): array
    {
        return [
            'trip_id' => $this->booking->trip_id,
            'booking_id' => $this->booking->id,
            'passenger_count' => $this->passengerCount,
            'pickup' => ['latitude' => $this->booking->pickup_location->latitude, 'longitude' => $this->booking->pickup_location->longitude, 'address' => $this->booking->pickup_address],
            'dropoff' => ['latitude' => $this->booking->dropoff_location->latitude, 'longitude' => $this->booking->dropoff_location->longitude, 'address' => $this->booking->dropoff_address],
            'fare' => (float) $this->booking->calculated_fare,
        ];
    }

    public static function safeDispatch(Booking $booking, string $driverId, int $passengerCount): void
    {
        SafeBroadcast::send(new static($booking, $driverId, $passengerCount));
    }
}
