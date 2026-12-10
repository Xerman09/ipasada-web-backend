<?php

namespace App\Services;

use App\Models\LostItem;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\Text;

/**
 * Lost and found. A "left something" support request becomes a tracked item tied to the ride,
 * its driver and its TODA. The driver is asked to check the tricycle; an admin or that TODA's
 * president moves it to found, returned or not found, and the passenger hears about each step.
 */
class LostItemService
{
    public function __construct(private ActivityLoggerService $logger, private PushNotificationService $push) {}

    /** From a LOST_ITEM support request. A passenger needs nothing more; a driver's needs the ride. */
    public function fromTicket(SupportTicket $ticket): ?LostItem
    {
        if ($ticket->category !== 'LOST_ITEM' || LostItem::where('support_ticket_id', $ticket->id)->exists()) {
            return null;
        }
        $booking = $ticket->booking()->with('trip')->first();
        $byDriver = $booking && $booking->trip?->driver_id === $ticket->user_id;
        if ($ticket->user?->role?->value === 'DRIVER' && ! $byDriver) {
            return null;   // a driver's report without the ride cannot name the passenger
        }

        $item = LostItem::create([
            'passenger_id' => $byDriver ? $booking->passenger_id : $ticket->user_id,
            'booking_id' => $booking?->id,
            'driver_id' => $booking?->trip?->driver_id,
            'toda_id' => $booking?->trip?->toda_id,
            'support_ticket_id' => $ticket->id,
            'description' => mb_substr($ticket->message, 0, 500),
            'status' => $byDriver ? 'FOUND' : 'REPORTED',
        ]);
        $this->logger->log('lost_item_reported', $item, null, ['status' => $item->status]);

        rescue(function () use ($item, $byDriver) {
            if ($byDriver) {
                $this->push->send($item->passenger, Text::for($item->passenger, 'Did you leave something?'), Text::for($item->passenger, 'Your driver found an item in the tricycle. iPasada will help you get it back.'), ['type' => 'LOST_ITEM', 'lost_item_id' => $item->id]);
            } elseif ($item->driver) {
                $this->push->send($item->driver, Text::for($item->driver, 'Please check your tricycle'), Text::for($item->driver, 'A passenger may have left something: {item} Tell your TODA president if you find it.', ['item' => mb_strimwidth($item->description, 0, 80, '…')]), ['type' => 'LOST_ITEM', 'lost_item_id' => $item->id]);
            }
        }, report: true);

        return $item;
    }

    public function update(LostItem $item, User $by, string $status, ?string $note): void
    {
        if (! array_key_exists($status, LostItem::LABELS) || $status === 'REPORTED') {
            throw new \InvalidArgumentException('Unknown status.');
        }
        if ($item->closed_at) {
            throw new \DomainException('This item is already closed.');
        }
        $old = $item->only(['status', 'note']);
        $closed = in_array($status, ['RETURNED', 'NOT_FOUND'], true);
        $item->update(['status' => $status, 'note' => $note, 'updated_by' => $by->id, 'closed_at' => $closed ? now() : null]);
        $item->ticket?->update($closed ? ['status' => 'RESOLVED', 'resolved_at' => now()] : ['status' => 'IN_PROGRESS']);
        $this->logger->log('lost_item_updated', $item, $old, $item->only(['status', 'note']));

        $body = match ($status) {
            'FOUND' => Text::msg('Good news: your item was found.'),
            'RETURNED' => Text::msg('Your item was marked returned to you.'),
            'NOT_FOUND' => Text::msg('Sorry, we could not find your item.'),
        };
        rescue(fn () => $this->push->send($item->passenger, Text::for($item->passenger, 'Lost item update'), trim(Text::for($item->passenger, $body).' '.($note ?? '')), ['type' => 'LOST_ITEM', 'lost_item_id' => $item->id]), report: true);
    }
}
