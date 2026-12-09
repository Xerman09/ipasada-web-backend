<?php

namespace App\Events;

use App\Support\SafeBroadcast;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A new chat message on a booking, for the passenger (App.Models.User.{id}) and the driver (driver.{id}). */
class TripMessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  list<string>  $passengerIds
     */
    public function __construct(public array $passengerIds, public ?string $driverId, public array $payload) {}

    public function broadcastOn(): array
    {
        return [
            ...array_map(fn (string $id) => new PrivateChannel('App.Models.User.'.$id), $this->passengerIds),
            ...($this->driverId ? [new PrivateChannel('driver.'.$this->driverId)] : []),
        ];
    }

    public function broadcastAs(): string
    {
        return 'TripMessageSent';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }

    public static function safeDispatch(array $passengerIds, ?string $driverId, array $payload): void
    {
        SafeBroadcast::send(new static($passengerIds, $driverId, $payload));
    }
}
