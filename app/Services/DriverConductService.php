<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\DriverConductAction;
use App\Models\DriverProfile;
use App\Models\QueueLog;
use App\Models\RatingFeedback;
use App\Models\SosIncident;
use App\Models\SupportTicket;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Support\Text;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The driver discipline record: warnings, time-limited suspensions and their end, plus a
 * timeline of everything that bears on a driver's conduct (low ratings, support requests about
 * their trips, SOS alerts on their trips). Conduct holds are kept apart from expiry holds: ending
 * a suspension reactivates a driver only when no expired paper still holds them.
 */
class DriverConductService
{
    /** Queue slots a suspended driver gives up. A trip in progress (ON_TRIP) is left to finish. */
    private const LIVE_QUEUE_STATUSES = ['WAITING', 'OFFERED', 'OFFLINE'];

    /** Longest suspension that can be given in one go. */
    public const MAX_SUSPENSION_DAYS = 90;

    public function __construct(
        private readonly ActivityLoggerService $logger,
        private readonly PushNotificationService $push,
    ) {}

    public function warn(User $driver, User $issuer, string $category, string $reason, ?string $bookingId = null, ?string $ticketId = null): DriverConductAction
    {
        $action = DriverConductAction::create([
            'driver_id' => $driver->id, 'action' => 'WARNING', 'category' => $category, 'reason' => trim($reason),
            'booking_id' => $bookingId, 'support_ticket_id' => $ticketId, 'issued_by' => $issuer->id,
        ]);
        $this->logger->log('driver_warned', $action, null, ['category' => $category]);
        $this->push->send($driver, Text::for($driver, 'You received a warning'), Text::for($driver, 'Open Account → Conduct notices in the app to read it.'), ['type' => 'CONDUCT_NOTICE', 'action_id' => $action->id]);

        return $action;
    }

    public function suspend(User $driver, User $issuer, string $category, string $reason, int $days, ?string $bookingId = null, ?string $ticketId = null): DriverConductAction
    {
        $until = now()->addDays(max(1, min(self::MAX_SUSPENSION_DAYS, $days)));
        $profile = DriverProfile::where('user_id', $driver->id)->firstOrFail();

        $action = DB::transaction(function () use ($driver, $issuer, $category, $reason, $until, $profile, $bookingId, $ticketId) {
            $action = DriverConductAction::create([
                'driver_id' => $driver->id, 'action' => 'SUSPENSION', 'category' => $category, 'reason' => trim($reason),
                'booking_id' => $bookingId, 'support_ticket_id' => $ticketId, 'suspended_until' => $until, 'issued_by' => $issuer->id,
            ]);
            $profile->update([
                'conduct_hold' => true,
                // An expired paper may already hold the driver (EXPIRED); that status stays.
                'verification_status' => $profile->verification_status === 'APPROVED' ? 'SUSPENDED' : $profile->verification_status,
            ]);
            TerminalQueue::where('driver_id', $driver->id)->whereIn('status', self::LIVE_QUEUE_STATUSES)->get()
                ->each(function (TerminalQueue $slot) use ($driver, $action) {
                    $slot->update(['status' => 'SUSPENDED']);
                    QueueLog::create(['terminal_id' => $slot->terminal_id, 'driver_id' => $driver->id, 'event' => 'CONDUCT_SUSPENDED', 'notes' => 'Suspended until '.$action->suspended_until->toDateTimeString()]);
                });

            return $action;
        });

        $this->logger->log('driver_suspended', $action, null, ['category' => $category, 'until' => $until->toIso8601String()]);
        $this->push->send($driver, Text::for($driver, 'Your account is suspended'), Text::for($driver, 'Until {until}. Open Account → Conduct notices to see why.', ['until' => $until->timezone('Asia/Manila')->format('M j, g:i A')]), ['type' => 'CONDUCT_NOTICE', 'action_id' => $action->id]);

        return $action;
    }

    /** Ends a suspension early (or withdraws a warning) with a reason. */
    public function lift(DriverConductAction $action, User $by, string $reason): bool
    {
        $action->update(['lifted_at' => now(), 'lifted_by' => $by->id, 'lift_reason' => trim($reason)]);
        $this->logger->log('driver_conduct_lifted', $action, null, ['reason' => $reason]);
        $released = $action->action === 'SUSPENSION' && $this->releaseIfClear($action->driver_id);
        if ($released && $action->driver) {
            $this->push->send($action->driver, Text::for($action->driver, 'Your suspension has ended'), Text::for($action->driver, 'You can join a queue again.'), ['type' => 'CONDUCT_NOTICE', 'action_id' => $action->id]);
        }

        return $released;
    }

    /** Scheduled: ends suspensions whose time is up. Returns how many drivers can work again. */
    public function liftEnded(): int
    {
        $released = 0;
        DriverConductAction::where('action', 'SUSPENSION')->whereNull('lifted_at')->where('suspended_until', '<=', now())
            ->with('driver')->get()
            ->each(function (DriverConductAction $action) use (&$released) {
                $action->update(['lifted_at' => $action->suspended_until, 'lift_reason' => 'Suspension period ended.']);
                if ($this->releaseIfClear($action->driver_id)) {
                    $released++;
                    if ($action->driver) {
                        $this->push->send($action->driver, Text::for($action->driver, 'Your suspension has ended'), Text::for($action->driver, 'You can join a queue again.'), ['type' => 'CONDUCT_NOTICE', 'action_id' => $action->id]);
                    }
                }
            });

        return $released;
    }

    /**
     * Clears the conduct hold once no suspension is in force. The driver becomes APPROVED again
     * only if no expired paper holds them (compliance_hold) and the status came from a hold.
     */
    public function releaseIfClear(string $driverId): bool
    {
        $profile = DriverProfile::where('user_id', $driverId)->first();
        if (! $profile || ! $profile->conduct_hold) {
            return false;
        }
        $stillActive = DriverConductAction::where('driver_id', $driverId)->where('action', 'SUSPENSION')->whereNull('lifted_at')
            ->where(fn ($q) => $q->whereNull('suspended_until')->orWhere('suspended_until', '>', now()))->exists();
        if ($stillActive) {
            return false;
        }
        $reactivate = $profile->verification_status === 'SUSPENDED' && ! $profile->compliance_hold;
        $profile->update(['conduct_hold' => false, ...($reactivate ? ['verification_status' => 'APPROVED'] : [])]);

        return $reactivate;
    }

    /**
     * Everything on a driver's record, newest first: conduct actions, 1–2 star ratings, support
     * requests about their trips and SOS alerts raised on their trips.
     *
     * @return Collection<int, array{at: Carbon, kind: string, title: string, detail: ?string, booking_id: ?string, ticket_id: ?string, action: ?DriverConductAction}>
     */
    public function timeline(string $driverId, int $limit = 100): Collection
    {
        $items = collect();

        DriverConductAction::where('driver_id', $driverId)->with(['issuer:id,full_name,role', 'lifter:id,full_name'])->latest()->limit($limit)->get()
            ->each(fn ($a) => $items->push([
                'at' => $a->created_at, 'kind' => $a->action, 'title' => ($a->action === 'WARNING' ? 'Warning' : 'Suspension').' · '.DriverConductAction::CATEGORIES[$a->category],
                'detail' => $a->reason, 'booking_id' => $a->booking_id, 'ticket_id' => $a->support_ticket_id, 'action' => $a,
            ]));

        RatingFeedback::where('driver_id', $driverId)->where('rating', '<=', 2)->latest()->limit($limit)->get()
            ->each(fn ($r) => $items->push([
                'at' => $r->created_at, 'kind' => 'LOW_RATING', 'title' => $r->rating.'-star rating',
                'detail' => $r->feedback_text, 'booking_id' => $r->booking_id, 'ticket_id' => null, 'action' => null,
            ]));

        $bookingIds = Booking::whereHas('trip', fn ($t) => $t->where('driver_id', $driverId))->pluck('id');
        SupportTicket::whereIn('booking_id', $bookingIds)->latest()->limit($limit)->get()
            ->each(fn ($t) => $items->push([
                'at' => $t->created_at, 'kind' => 'SUPPORT', 'title' => 'Support request · '.str_replace('_', ' ', strtolower($t->category)),
                'detail' => $t->message, 'booking_id' => $t->booking_id, 'ticket_id' => $t->id, 'action' => null,
            ]));

        SosIncident::whereHas('trip', fn ($t) => $t->where('driver_id', $driverId))->with('reporter:id,full_name')->latest()->limit($limit)->get()
            ->each(fn ($s) => $items->push([
                'at' => $s->created_at, 'kind' => 'SOS', 'title' => 'SOS on a trip ('.str_replace('_', ' ', strtolower($s->status)).')',
                'detail' => $s->reporter?->full_name ? 'Raised by '.$s->reporter->full_name : null, 'booking_id' => null, 'ticket_id' => null, 'action' => null,
            ]));

        return $items->sortByDesc(fn ($i) => $i['at'])->values()->take($limit);
    }
}
