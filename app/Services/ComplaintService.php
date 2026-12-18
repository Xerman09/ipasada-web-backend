<?php

namespace App\Services;

use App\Models\ConductReview;
use App\Models\SupportTicket;
use App\Models\SupportTicketEvent;
use App\Models\SystemConfiguration;
use App\Models\Toda;
use App\Models\Town;
use App\Models\User;
use App\Support\Text;
use App\Support\TodaHours;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 26: complaints with deadlines. Each request gets an owner and a deadline when it comes in:
 * a ride problem goes to the TODA of the driver who carried it; safety, money, account and
 * everything else stays with iPasada support. Owners get a reminder before the deadline. A late
 * TODA request is taken over by iPasada; a late iPasada request is flagged to the support lead.
 * Every step is recorded, and the passenger rates the outcome. Repeated complaints about one
 * driver open a conduct review.
 *
 * Phase 37.3: a TODA's deadline counts only its open hours and skips holidays (TodaHours), since
 * TODA officers answer by day. iPasada's deadlines, including safety ones, run around the clock.
 *
 * Phase 37.4: a late iPasada request is flagged twice: once when it passes the deadline, and again
 * SUPPORT_SECOND_ALERT_HOURS later if it is still open. Phase 37.5: both alerts also go straight to
 * whoever is on call in the weekly rota (OnCallService).
 */
class ComplaintService
{
    /** Requests that are complaints about the driver of the ride. */
    public const COMPLAINT_CATEGORIES = ['RIDE_ISSUE', 'SAFETY', 'PAYMENT'];

    /** Complaints the driver's TODA handles first. */
    public const TODA_CATEGORIES = ['RIDE_ISSUE'];

    /** Hours iPasada gets after taking a request over from a TODA. */
    public const TAKEOVER_HOURS = 24;

    public const SETTINGS = [
        'SUPPORT_DEADLINE_HOURS' => 48,
        'SUPPORT_SAFETY_DEADLINE_HOURS' => 12,
        'SUPPORT_REMINDER_HOURS' => 6,
        'SUPPORT_SECOND_ALERT_HOURS' => 4,
        'COMPLAINT_REVIEW_COUNT' => 3,
        'COMPLAINT_REVIEW_DAYS' => 30,
    ];

    public function __construct(private ActivityLoggerService $logger, private PushNotificationService $push, private OnCallService $onCall) {}

    /** Phase 35.5: a town's own deadline wins over the system setting. */
    public static function setting(string $key, ?string $town = null): int
    {
        $value = Town::setting($town, $key) ?? SystemConfiguration::where('key', $key)->value('value');

        return is_numeric($value) ? max(0, (int) $value) : self::SETTINGS[$key];
    }

    /** A new request: owner, deadline, first steps, and the repeat-complaint check. */
    public function open(SupportTicket $ticket): SupportTicket
    {
        $trip = $ticket->booking()->with('trip')->first()?->trip;
        // A complaint is about the driver only when someone else (the passenger) sends it.
        $driverId = $trip && $trip->driver_id !== $ticket->user_id && in_array($ticket->category, self::COMPLAINT_CATEGORIES, true) ? $trip->driver_id : null;
        $toda = $trip?->toda_id ? Toda::find($trip->toda_id) : null;
        $toTheToda = $driverId && $toda?->president_user_id && in_array($ticket->category, self::TODA_CATEGORIES, true);

        // Phase 35.5: the ride's town decides the deadline, else the sender's town.
        $town = $toda?->lgu_municipality ?? ($ticket->user ? Town::ofUser($ticket->user) : null);
        $hours = self::setting($ticket->category === 'SAFETY' ? 'SUPPORT_SAFETY_DEADLINE_HOURS' : 'SUPPORT_DEADLINE_HOURS', $town);
        $ticket->update([
            'owner' => $toTheToda ? 'TODA' : 'IPASADA',
            'toda_id' => $trip?->toda_id,
            'driver_id' => $driverId,
            'due_at' => $toTheToda ? TodaHours::forTown($town)->addOpenHours($ticket->created_at, $hours) : $ticket->created_at->copy()->addHours($hours),
        ]);

        $this->step($ticket, 'CREATED', $ticket->user?->hasRole('DRIVER') ? 'DRIVER' : 'PASSENGER', $ticket->user_id);
        $this->step($ticket, 'ASSIGNED', 'SYSTEM', null, ($toTheToda ? $toda->name : 'iPasada support').' will answer by '.$this->when($ticket->due_at).'.');

        if ($toTheToda) {
            $this->notifyPresident($toda, Text::msg('New complaint to answer'), Text::msg('A passenger reported a problem with a ride. Answer by {when}.'), $ticket, ['when' => $this->when($ticket->due_at)]);
        }
        if ($driverId) {
            $this->checkRepeat($driverId, $trip->toda_id, $ticket);
        }

        return $ticket;
    }

    /** A reply from the TODA or iPasada, shown in the app with a notification. */
    public function reply(SupportTicket $ticket, User $by, string $text, string $status): void
    {
        $role = $by->isAdmin() ? 'IPASADA' : 'TODA';
        $old = $ticket->status;
        $ticket->update([
            'reply' => trim($text),
            'status' => $status,
            'replied_by' => $by->id,
            'replied_at' => now(),
            'resolved_at' => $status === 'RESOLVED' ? now() : null,
        ]);
        $this->step($ticket, 'REPLY', $role, $by->id, $role === 'TODA' ? 'Your TODA replied.' : 'iPasada support replied.');
        if ($status === 'RESOLVED') {
            $this->step($ticket, 'RESOLVED', $role, $by->id);
        }
        $this->logger->log('support_ticket_replied', $ticket, ['status' => $old], ['status' => $status, 'by' => $role]);

        if ($ticket->user) {
            $u = $ticket->user;
            $from = $role === 'TODA' ? ($ticket->toda?->name ?? 'Your TODA') : 'iPasada support';
            $this->push->send($u, Text::for($u, '{from} replied', ['from' => $from]), Text::for($u, $status === 'RESOLVED'
                ? 'Your request is resolved. Open Help center → My requests to read it and rate how it was handled.'
                : 'Open Help center → My requests to read it.'), ['type' => 'SUPPORT_REPLY', 'ticket_id' => $ticket->id]);
        }
    }

    /** Pass a request to the other team: a TODA hands it to iPasada, or iPasada sends a ride problem to the TODA. */
    public function handOver(SupportTicket $ticket, User $by, string $to, ?string $note): void
    {
        abort_if($ticket->status === 'RESOLVED', 422, 'This request is already resolved.');
        abort_if($to === 'TODA' && ! $ticket->toda_id, 422, 'This request is not about a TODA ride.');
        abort_if($to === $ticket->owner, 422, 'It is already with that team.');

        $town = Town::ofToda($ticket->toda_id);
        $due = $to === 'IPASADA' ? now()->addHours(self::TAKEOVER_HOURS) : TodaHours::forTown($town)->addOpenHours(now(), self::setting('SUPPORT_DEADLINE_HOURS', $town));
        $ticket->update(['owner' => $to, 'due_at' => $due, 'reminded_at' => null, 'escalated_at' => null, 'second_alert_at' => null]);
        $this->step($ticket, 'REASSIGNED', $by->isAdmin() ? 'IPASADA' : 'TODA', $by->id,
            ($to === 'IPASADA' ? 'Passed to iPasada support' : 'Passed to '.($ticket->toda?->name ?? 'the TODA')).', answer by '.$this->when($due).'.');
        if ($note) {
            $this->step($ticket, 'REASSIGNED', $by->isAdmin() ? 'IPASADA' : 'TODA', $by->id, 'Note: '.mb_substr($note, 0, 400), false);
        }
        $this->logger->log('support_ticket_handed_over', $ticket, null, ['to' => $to]);
        if ($to === 'TODA' && $ticket->toda) {
            $this->notifyPresident($ticket->toda, Text::msg('Complaint sent to your TODA'), Text::msg('iPasada passed a passenger complaint to you. Answer by {when}.'), $ticket, ['when' => $this->when($due)]);
        }
    }

    /** The passenger rates a resolved request once, 1 to 5. */
    public function rate(SupportTicket $ticket, int $rating, ?string $comment): void
    {
        abort_unless($ticket->status === 'RESOLVED', 422, 'You can rate a request once it is resolved.');
        abort_if($ticket->rating !== null, 422, 'You already rated this request.');
        $ticket->update(['rating' => $rating, 'rating_comment' => filled($comment) ? trim($comment) : null, 'rated_at' => now()]);
        $this->step($ticket, 'RATED', 'PASSENGER', $ticket->user_id, "You rated how it was handled {$rating} of 5.");
    }

    /**
     * Scheduled: reminders before the deadline, and what happens when it passes.
     *
     * @return array{reminded: int, escalated: int, late: int, late_again: int}
     */
    public function tick(): array
    {
        $counts = ['reminded' => 0, 'escalated' => 0, 'late' => 0, 'late_again' => 0];
        $onCall = $this->onCall->current();
        $told = $onCall ? " and {$onCall->full_name} (on call)" : '';
        $late = collect();
        $stillLate = collect();
        $open = fn () => SupportTicket::where('status', '!=', 'RESOLVED')->whereNotNull('due_at');

        $open()->whereNull('reminded_at')->where('due_at', '>', now())->where('due_at', '<=', now()->addHours(self::setting('SUPPORT_REMINDER_HOURS')))
            ->with('toda')->get()->each(function (SupportTicket $t) use (&$counts) {
                $t->update(['reminded_at' => now()]);
                $this->step($t, 'REMINDER', 'SYSTEM', null, 'Due '.$this->when($t->due_at).'.', false);
                if ($t->owner === 'TODA' && $t->toda) {
                    $this->notifyPresident($t->toda, Text::msg('Complaint due soon'), Text::msg('Answer the passenger by {when}, or iPasada takes it over.'), $t, ['when' => $this->when($t->due_at)]);
                }
                $counts['reminded']++;
            });

        $open()->where('due_at', '<=', now())->whereNull('escalated_at')->with('toda')->get()
            ->each(function (SupportTicket $t) use (&$counts, $told, $late) {
                if ($t->owner === 'TODA') {
                    // The TODA ran out of time: iPasada takes over with a fresh, shorter deadline.
                    $due = now()->addHours(self::TAKEOVER_HOURS);
                    $t->update(['owner' => 'IPASADA', 'due_at' => $due, 'reminded_at' => null]);
                    $this->step($t, 'ESCALATED', 'SYSTEM', null, 'Taking longer than promised, so iPasada support took over. Answer by '.$this->when($due).'.');
                    $this->logger->log('support_ticket_escalated', $t, null, ['from' => 'TODA']);
                    $counts['escalated']++;

                    return;
                }
                $t->update(['escalated_at' => now()]);
                $this->step($t, 'LATE', 'SYSTEM', null, "Past the deadline; flagged to the support lead{$told}.", false);
                $late->push($t);
                $counts['late']++;
            });

        // Phase 37.4: still open some hours after the first flag, so the lead is told again.
        $again = max(1, self::setting('SUPPORT_SECOND_ALERT_HOURS'));
        $open()->where('owner', 'IPASADA')->whereNotNull('escalated_at')->whereNull('second_alert_at')->where('escalated_at', '<=', now()->subHours($again))->get()
            ->each(function (SupportTicket $t) use (&$counts, $again, $told, $stillLate) {
                $t->update(['second_alert_at' => now()]);
                $this->step($t, 'LATE_AGAIN', 'SYSTEM', null, "Still open {$again} hours after the first flag; the support lead{$told} told again.", false);
                $stillLate->push($t);
                $this->logger->log('support_ticket_late_again', $t, null, ['hours' => $again]);
                $counts['late_again']++;
            });

        $who = $onCall ? "\n\n{$onCall->full_name} is on call and was told too." : "\n\nNo one is on call right now. Fill the gap in Support inbox → On-call rota.";
        if ($counts['late'] > 0) {
            AlertService::problem('support-late', 'Support requests are past their deadline',
                SupportTicket::where('status', '!=', 'RESOLVED')->whereNotNull('escalated_at')->count().' support requests are late. Open the Support inbox and filter Late.'.$who);
        }
        if ($counts['late_again'] > 0) {
            AlertService::problem('support-late-again', 'Support requests are still late (second alert)',
                $counts['late_again']." support requests are still open {$again} hours after they were first flagged late. Answer them or pass them on now: open the Support inbox and filter Late.".$who);
        }
        $this->onCall->tell($onCall, $late, $stillLate);

        return $counts;
    }

    /** Opens (or adds to) a conduct review once a driver collects enough complaints in the window. */
    public function checkRepeat(string $driverId, ?string $todaId, SupportTicket $latest): ?ConductReview
    {
        $days = self::setting('COMPLAINT_REVIEW_DAYS');
        $ids = SupportTicket::where('driver_id', $driverId)->whereIn('category', self::COMPLAINT_CATEGORIES)
            ->where('created_at', '>=', now()->subDays($days))->pluck('id');
        if ($ids->count() < self::setting('COMPLAINT_REVIEW_COUNT')) {
            return null;
        }

        return DB::transaction(function () use ($driverId, $todaId, $ids, $days, $latest) {
            $review = ConductReview::where('driver_id', $driverId)->where('status', 'OPEN')->lockForUpdate()->first();
            $reason = $ids->count()." complaints in {$days} days.";
            if ($review) {
                $review->update(['ticket_ids' => $ids->merge($review->ticket_ids)->unique()->values()->all(), 'reason' => $reason]);

                return $review;
            }
            $review = ConductReview::create(['driver_id' => $driverId, 'toda_id' => $todaId, 'reason' => $reason, 'ticket_ids' => $ids->values()->all()]);
            $this->logger->log('conduct_review_opened', $review, null, ['complaints' => $ids->count()]);
            // Phase 37.6: the driver hears about it and can give their side in the app.
            if ($driver = User::find($driverId)) {
                rescue(fn () => $this->push->send($driver, Text::for($driver, 'Your rides are being reviewed'),
                    Text::for($driver, 'Passengers sent {count} complaints in {days} days. Open Account → Conduct notices to give your side.', ['count' => $ids->count(), 'days' => $days]),
                    ['type' => 'CONDUCT_REVIEW', 'review_id' => $review->id]), report: false);
                $review->update(['driver_notified_at' => now()]);
            }
            if ($todaId && ($toda = Toda::find($todaId))) {
                $this->notifyPresident($toda, Text::msg('A driver needs a review'), Text::msg('One of your drivers has {count} complaints in {days} days. Open Complaints in the portal.'), $latest, ['count' => $ids->count(), 'days' => $days]);
            }

            return $review;
        });
    }

    /** Phase 37.6: the driver's side of an open review. Their TODA president is told. */
    public function respond(ConductReview $review, User $driver, string $text): ConductReview
    {
        abort_unless($review->driver_id === $driver->id, 404, 'Review not found.');
        abort_unless($review->status === 'OPEN', 422, 'This review is closed.');
        $first = $review->driver_response === null;
        $review->update(['driver_response' => trim($text), 'driver_responded_at' => now()]);
        $this->logger->log('conduct_review_driver_response', $review, null, ['first' => $first]);
        if ($review->toda && ($president = $review->toda->president)) {
            rescue(fn () => $this->push->send($president, Text::for($president, 'A driver gave their side'),
                Text::for($president, '{name} answered the complaints about them. Open Complaints in the portal to read it.', ['name' => $driver->full_name]),
                ['type' => 'TODA_COMPLAINT', 'review_id' => $review->id]), report: false);
        }

        return $review;
    }

    /** Closes a driver's open review: after a warning or suspension, or when someone decides no action is needed. */
    public function closeReviews(string $driverId, User $by, string $outcome): int
    {
        $n = 0;
        ConductReview::where('driver_id', $driverId)->where('status', 'OPEN')->get()->each(function (ConductReview $r) use ($by, $outcome, &$n) {
            $r->update(['status' => 'CLOSED', 'outcome' => mb_substr($outcome, 0, 500), 'closed_by' => $by->id, 'closed_at' => now()]);
            $this->logger->log('conduct_review_closed', $r, null, ['outcome' => $outcome]);
            $n++;
        });

        return $n;
    }

    /** @return Collection<int, ConductReview> */
    public function openReviews(?string $todaId = null): Collection
    {
        return ConductReview::where('status', 'OPEN')->when($todaId, fn ($q) => $q->where('toda_id', $todaId))
            ->with(['driver:id,full_name', 'driver.driverProfile:id,user_id', 'toda:id,code'])->latest()->get();
    }

    private function step(SupportTicket $ticket, string $kind, string $role, ?string $actorId, ?string $note = null, bool $public = true): void
    {
        SupportTicketEvent::create(['support_ticket_id' => $ticket->id, 'kind' => $kind, 'actor_role' => $role, 'actor_id' => $actorId, 'note' => $note, 'is_public' => $public]);
    }

    private function notifyPresident(Toda $toda, string $title, string $body, SupportTicket $ticket, array $vars = []): void
    {
        if ($president = $toda->president) {
            rescue(fn () => $this->push->send($president, Text::for($president, $title, $vars), Text::for($president, $body, $vars), ['type' => 'TODA_COMPLAINT', 'ticket_id' => $ticket->id]), report: false);
        }
    }

    private function when($at): string
    {
        return $at->copy()->timezone('Asia/Manila')->format('M j, g:i A');
    }
}
