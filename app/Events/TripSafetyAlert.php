<?php

namespace App\Events;

use App\Models\Trip;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Automatic trip warning for dispatch (route deviation or a long unexplained stop), on private-command-center. */
class TripSafetyAlert implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public const ROUTE_DEVIATION = 'ROUTE_DEVIATION';

    public const STATIONARY = 'STATIONARY';

    public function __construct(public Trip $trip, public string $type, public string $message, public float $latitude, public float $longitude) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('command-center')];
    }

    public function broadcastAs(): string
    {
        return 'TripSafetyAlert';
    }

    public function broadcastWith(): array
    {
        return [
            'trip_id' => $this->trip->id,
            'driver_id' => $this->trip->driver_id,
            'toda_id' => $this->trip->toda_id,
            'type' => $this->type,
            'message' => $this->message,
            'lat' => $this->latitude,
            'lng' => $this->longitude,
            'at' => now()->toIso8601String(),
        ];
    }
}
