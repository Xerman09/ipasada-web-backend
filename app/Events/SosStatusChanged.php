<?php

namespace App\Events;

use App\Models\SosIncident;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Broadcast on private-command-center when an SOS is triggered or its status changes.
 */
class SosStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public SosIncident $incident) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('command-center')];
    }

    public function broadcastAs(): string
    {
        return 'SosStatusChanged';
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->incident->id,
            'status' => $this->incident->status,
            'lat' => $this->incident->location?->latitude,
            'lng' => $this->incident->location?->longitude,
        ];
    }

    public static function safeDispatch(SosIncident $incident): void
    {
        rescue(fn () => broadcast(new static($incident)), report: true);
    }
}
