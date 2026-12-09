<?php

namespace App\Events;

use App\Models\DispatchLog;
use App\Models\TerminalQueue;
use App\Services\FareCalculatorService;
use App\Services\TerminalQueueService;
use App\Support\Assistance;
use App\Support\SafeBroadcast;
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
        $fares = app(FareCalculatorService::class);
        // The driver is at their terminal, so measure from there to the passenger.
        $terminal = TerminalQueue::with('terminal')->where('driver_id', $this->offer->driver_id)
            ->whereIn('status', TerminalQueueService::LIVE_STATUSES)->first()?->terminal;

        return [
            'offer_id' => $this->offer->id,
            'booking_id' => $b->id,
            'trip_type' => $b->trip_type,
            'pickup' => ['latitude' => $b->pickup_location->latitude, 'longitude' => $b->pickup_location->longitude, 'address' => $b->pickup_address],
            'dropoff' => ['latitude' => $b->dropoff_location->latitude, 'longitude' => $b->dropoff_location->longitude, 'address' => $b->dropoff_address],
            'fare' => (float) $b->calculated_fare,
            'has_baggage' => (bool) $b->has_baggage,
            'assistance' => Assistance::forDriver($b->assistance),
            'pickup_note' => $b->pickup_note,
            // Phase 24: a pabili or padala, so the driver knows before accepting.
            'errand' => $b->errand ? ['kind' => $b->errand->kind, 'items' => $b->errand->items, 'budget' => $b->errand->budget !== null ? (float) $b->errand->budget : null, 'errand_fee' => (float) $b->errand->errand_fee] : null,
            'pickup_distance_meters' => $terminal ? (int) round($fares->distanceMeters($terminal->location, $b->pickup_location)) : null,
            'ride_distance_meters' => (int) round($fares->distanceMeters($b->pickup_location, $b->dropoff_location)),
            'expires_in' => self::OFFER_SECONDS,
            'offered_at' => $this->offer->offered_at?->toIso8601String(),
        ];
    }

    public static function safeDispatch(DispatchLog $offer): void
    {
        SafeBroadcast::send(new static($offer));
    }
}
