<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** The driver's live position for the passenger's map, on private-trip.{tripId}. */
class DriverLocationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public string $tripId,
        public float $latitude,
        public float $longitude,
        public ?float $speedKmh,
        public ?float $heading,
        public string $recordedAt,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('trip.'.$this->tripId)];
    }

    public function broadcastAs(): string
    {
        return 'DriverLocationUpdated';
    }

    public function broadcastWith(): array
    {
        return [
            'trip_id' => $this->tripId,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'speed_kmh' => $this->speedKmh,
            'heading' => $this->heading,
            'recorded_at' => $this->recordedAt,
        ];
    }
}
