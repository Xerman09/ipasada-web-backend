<?php

namespace App\Events;

use App\Models\Booking;
use App\Models\Trip;
use App\Support\SafeBroadcast;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Trip progress on private-trip.{tripId} (driver and booked passengers). On arrival it
 * carries the 5-minute wait countdown for that passenger. Boarding PINs are never sent.
 */
class TripStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public const WAIT_SECONDS = 300;

    public function __construct(public Trip $trip, public string $event, public ?Booking $booking = null) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('trip.'.$this->trip->id)];
    }

    public function broadcastAs(): string
    {
        return 'TripStatusChanged';
    }

    public function broadcastWith(): array
    {
        $payload = ['trip_id' => $this->trip->id, 'trip_status' => $this->trip->status, 'event' => $this->event];

        if ($this->booking) {
            $payload['booking'] = ['id' => $this->booking->id, 'status' => $this->booking->status];
        }
        if ($this->event === 'DRIVER_ARRIVED' && $this->booking?->driver_arrived_at) {
            $payload['wait'] = [
                'seconds' => self::WAIT_SECONDS,
                'arrived_at' => $this->booking->driver_arrived_at->toIso8601String(),
                'ends_at' => $this->booking->driver_arrived_at->copy()->addSeconds(self::WAIT_SECONDS)->toIso8601String(),
            ];
        }

        return $payload;
    }

    public static function safeDispatch(Trip $trip, string $event, ?Booking $booking = null): void
    {
        SafeBroadcast::send(new static($trip, $event, $booking));
    }
}
