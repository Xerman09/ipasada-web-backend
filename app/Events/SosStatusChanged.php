<?php

namespace App\Events;

use App\Models\SosIncident;
use App\Support\SafeBroadcast;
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
        $reporter = $this->incident->reporter;

        return [
            'id' => $this->incident->id,
            'status' => $this->incident->status,
            'priority' => $this->incident->status === 'TRIGGERED' ? 'HIGH' : 'NORMAL',
            'lat' => $this->incident->location?->latitude,
            'lng' => $this->incident->location?->longitude,
            'trip_id' => $this->incident->trip_id,
            'reporter' => $reporter ? ['name' => $reporter->full_name, 'role' => $reporter->role?->value, 'phone' => $reporter->phone_number] : null,
            'created_at' => $this->incident->created_at?->toIso8601String(),
        ];
    }

    public static function safeDispatch(SosIncident $incident): void
    {
        SafeBroadcast::send(new static($incident));
    }
}
