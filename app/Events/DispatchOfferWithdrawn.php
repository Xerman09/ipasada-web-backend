<?php

namespace App\Events;

use App\Support\SafeBroadcast;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A ride offer taken back before the driver answered (the passenger cancelled), on
 * private-driver.{driverId}, so the rider app closes the offer at once instead of letting the
 * 20-second timer run out. The driver keeps their place in line.
 */
class DispatchOfferWithdrawn implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public string $driverId, public string $offerId, public string $reason = 'PASSENGER_CANCELLED') {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('driver.'.$this->driverId)];
    }

    public function broadcastAs(): string
    {
        return 'DispatchOfferWithdrawn';
    }

    public function broadcastWith(): array
    {
        return ['offer_id' => $this->offerId, 'reason' => $this->reason];
    }

    public static function safeDispatch(string $driverId, string $offerId, string $reason = 'PASSENGER_CANCELLED'): void
    {
        SafeBroadcast::send(new static($driverId, $offerId, $reason));
    }
}
