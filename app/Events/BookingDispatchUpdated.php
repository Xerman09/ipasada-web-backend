<?php

namespace App\Events;

use App\Models\Booking;
use App\Services\AssistedBookingService;
use App\Support\SafeBroadcast;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells the passenger what is happening with their booking, on private-App.Models.User.{passengerId}:
 * REOFFERED (trying another driver), ACCEPTED, or CANCELLED (no driver took it).
 */
class BookingDispatchUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public Booking $booking, public string $state, public string $message) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('App.Models.User.'.$this->booking->passenger_id)];
    }

    public function broadcastAs(): string
    {
        return 'BookingDispatchUpdated';
    }

    public function broadcastWith(): array
    {
        return [
            'booking_id' => $this->booking->id,
            'state' => $this->state,
            'booking_status' => $this->booking->status,
            'trip_id' => $this->booking->trip_id,
            'message' => $this->message,
        ];
    }

    public static function safeDispatch(Booking $booking, string $state, string $message): void
    {
        SafeBroadcast::send(new static($booking, $state, $message));
        // Phase 21: riders booked by a dispatcher or by text have no app, so they get a text.
        if ($booking->contact_phone) {
            rescue(fn () => app(AssistedBookingService::class)->textUpdate($booking, $state), report: true);
        }
    }
}
