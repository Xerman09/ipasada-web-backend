<?php

namespace App\Services;

use App\Events\BookingDispatchUpdated;
use App\Events\DispatchOfferSent;
use App\Events\DispatchOfferWithdrawn;
use App\Events\PassengerJoinedTrip;
use App\Events\TerminalQueueUpdated;
use App\Exceptions\DispatchException;
use App\Jobs\CheckDriverOfferTimeoutJob;
use App\Jobs\RetryAssistedDispatchJob;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\DispatchMiss;
use App\Models\Payment;
use App\Models\ScheduledRide;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Toda;
use App\Models\Town;
use App\Models\Trip;
use App\Models\User;
use App\Services\Fare\FareQuote;
use App\Services\Payments\RidePaymentService;
use App\Support\Assistance;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Throwable;

/**
 * Dispatch engine (Task 6.1).
 *
 *   IRIDE          solo ride: offered to the first WAITING driver at the nearest terminal.
 *   WERIDE         terminal-only pooling: passengers at the same terminal share one tricycle
 *                  until it is full (STANDARD_PASSENGER_CAPACITY) or leaves.
 *   WERIDE_SHARED  en-route pooling: joins a shared trip already moving the same way with a
 *                  free seat, otherwise starts a new one through the queue.
 *
 * A trip needs a driver and vehicle, so it is created when the driver accepts the offer.
 * Each passenger's fare is their own (FareCalculatorService), never the combined route.
 */
class DispatchService
{
    public const IDEMPOTENCY_TTL_SECONDS = 86_400;

    /** Furthest terminal an IRIDE / new pooled trip is dispatched from. */
    public const MAX_DISPATCH_METERS = 5000;

    /** WERIDE pickups must be at the terminal. */
    public const TERMINAL_POOL_RADIUS_METERS = 200;

    /** WERIDE_SHARED: the trip's driver must be this close to the new pickup... */
    public const SHARED_PICKUP_RADIUS_METERS = 1000;

    /** ...and both rides must head within this many degrees of each other. */
    public const SHARED_MAX_HEADING_DIFF_DEGREES = 30;

    /** Accepting a few seconds after the 20-second window is tolerated (network delay). */
    public const OFFER_GRACE_SECONDS = 5;

    /** Drivers offered one booking before it is cancelled (Task 6.2). */
    public const MAX_OFFER_ATTEMPTS = 5;

    /** Phase 36.3: how long a wheelchair ride waits for a tagged driver, unless an admin changes it. */
    public const DEFAULT_ASSIST_WAIT_SECONDS = 180;

    /** Phase 36.3: how often a waiting wheelchair ride looks at the line again. */
    public const ASSIST_RETRY_SECONDS = 30;

    /** Bookings that occupy a seat. */
    public const SEATED_STATUSES = ['ACCEPTED', 'BOARDED'];

    public const ACTIVE_BOOKING_STATUSES = ['PENDING', 'ACCEPTED', 'BOARDED'];

    public function __construct(
        private readonly BookingOriginTrackerService $origin,
        private readonly FareCalculatorService $fares,
        private readonly TerminalQueueService $queue,
    ) {}

    /**
     * @param  array{trip_type: string, pickup_latitude: float, pickup_longitude: float, dropoff_latitude: float, dropoff_longitude: float,
     *     pickup_address?: ?string, dropoff_address?: ?string, payment_method: string,
     *     booker_latitude: float, booker_longitude: float, gps_accuracy_meters: float, is_mock_gps: bool}  $data
     * @return array{booking: Booking, quote: ?FareQuote, dispatch: array, replayed: bool}
     *
     * @throws DispatchException and the origin / payment exceptions from BookingOriginTrackerService
     */
    public function createBooking(User $passenger, array $data, string $idempotencyKey): array
    {
        $key = 'idempotency:booking:'.$passenger->id.':'.hash('sha256', $idempotencyKey);

        // SET NX claims the key; a second request with the same key gets the first result.
        if (! Redis::set($key, 'pending', 'EX', self::IDEMPOTENCY_TTL_SECONDS, 'NX')) {
            $existing = Redis::get($key);
            $booking = $existing && $existing !== 'pending' ? Booking::find($existing) : null;
            if (! $booking) {
                throw new DispatchException(DispatchException::DUPLICATE_REQUEST, 'This booking request is already being processed.');
            }

            return ['booking' => $booking, 'quote' => null, 'dispatch' => $this->dispatchSummary($booking), 'replayed' => true];
        }

        try {
            $result = $this->book($passenger, $data);
            Redis::set($key, $result['booking']->id, 'EX', self::IDEMPOTENCY_TTL_SECONDS);

            return $result + ['replayed' => false];
        } catch (Throwable $e) {
            Redis::del($key);   // a failed attempt can be retried with the same key
            throw $e;
        }
    }

    private function book(User $passenger, array $data): array
    {
        if (Booking::where('passenger_id', $passenger->id)->whereIn('status', self::ACTIVE_BOOKING_STATUSES)->exists()) {
            throw new DispatchException(DispatchException::ACTIVE_BOOKING, 'You already have a ride in progress. Finish or cancel it first.');
        }

        // Phase 24: a pabili or padala is always a solo trip.
        $errand = isset($data['errand']) ? app(ErrandService::class)->prepare($data['errand'], $data['payment_method']) : null;
        $type = $errand ? 'IRIDE' : $data['trip_type'];
        $pickup = new Point((float) $data['pickup_latitude'], (float) $data['pickup_longitude'], 4326);
        $dropoff = new Point((float) $data['dropoff_latitude'], (float) $data['dropoff_longitude'], 4326);
        $booker = new Point((float) $data['booker_latitude'], (float) $data['booker_longitude'], 4326);

        // Phase 27: help the passenger needs. A wheelchair takes the tricycle's room, so it rides solo.
        $assistance = Assistance::normalize($data['assistance'] ?? null);
        if ($assistance && array_intersect($assistance, Assistance::SOLO_ONLY) && $type !== 'IRIDE') {
            throw ValidationException::withMessages(['trip_type' => 'A wheelchair needs a tricycle to yourself. Choose iRide.']);
        }

        // Phase 25: no pickups or drop-offs on roads the town closed to tricycles.
        app(RoadRestrictionService::class)->assertAllowed($pickup, $dropoff);

        // TODA areas: only the TODA whose area holds the pickup (or its neighbours, if it allows) serves it.
        $areaToda = app(TodaAreaService::class)->todaAtOrFail($pickup);

        // Phase 23: points or a voucher, checked before anything is dispatched.
        $reward = array_filter(['points' => (bool) ($data['use_points'] ?? false), 'voucher_id' => $data['voucher_id'] ?? null]);
        if ($reward) {
            app(RewardService::class)->assertUsable($passenger, $reward);
        }

        // For pabili the passenger waits at home (the drop-off), not at the store.
        $assessment = $this->origin->assess($passenger, $errand && $errand['kind'] === 'PABILI' ? $dropoff : $pickup, $booker, (float) $data['gps_accuracy_meters'], (bool) $data['is_mock_gps']);
        $this->origin->enforcePaymentRequirement($passenger, $assessment, $data['payment_method']);

        $base = [
            'passenger_id' => $passenger->id,
            'trip_type' => $type,
            'pickup_location' => $pickup,
            'dropoff_location' => $dropoff,
            'pickup_address' => $data['pickup_address'] ?? null,
            'dropoff_address' => $data['dropoff_address'] ?? null,
            'has_baggage' => (bool) ($data['has_baggage'] ?? false) || in_array('BAGGAGE', $assistance ?? [], true),
            'assistance' => $assistance,
            'pickup_note' => filled($data['pickup_note'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $data['pickup_note'])) : null,
            ...collect($assessment->toArray())->except('risk_factors')->all(),
            'boarding_pin' => self::boardingPin(),
            'share_token' => Str::random(64),
            'reward' => $reward ?: null,
            'errand' => $errand,
        ];

        // Pooled rides first try to join a trip that has a free seat.
        $trip = match ($type) {
            'WERIDE' => $this->openTerminalPool($this->terminalAt($pickup, $areaToda)),
            'WERIDE_SHARED' => $this->matchingSharedTrip($pickup, $dropoff, $areaToda),
            default => null,
        };

        if ($trip) {
            return $this->joinTrip($trip, $base, $passenger, $data['payment_method']);
        }

        return $this->countingMisses($areaToda->id, function () use ($type, $pickup, $areaToda, $base, $passenger, $data) {
            $terminal = $type === 'WERIDE' ? $this->terminalAt($pickup, $areaToda) : $this->nearestTerminalForArea($areaToda, $pickup);

            return $this->offerToQueue($terminal, $base, $passenger, $data['payment_method']);
        });
    }

    /**
     * Phase 32.3: runs a booking step and records a "no driver" refusal as a dispatch miss.
     * Called outside the booking transaction, so the record survives its rollback.
     *
     * @template T
     *
     * @param  callable(): T  $step
     * @return T
     */
    private function countingMisses(string $todaId, callable $step): mixed
    {
        try {
            return $step();
        } catch (DispatchException $e) {
            if ($e->reason === DispatchException::NO_DRIVER) {
                DispatchMiss::record($todaId, DispatchMiss::NONE_WAITING);
            }
            throw $e;
        }
    }

    /**
     * A ride booked ahead (Phase 20) becomes a normal booking 10 minutes before pickup. If a
     * driver accepted it in advance and is free, it goes straight to them (ACCEPTED, with a trip);
     * otherwise it is offered to the nearest terminal line like any iRide. The passenger was not
     * at the pickup when booking, so there is no origin check: scheduled rides are only for
     * identity-verified passengers paying cash.
     *
     * @throws DispatchException NO_DRIVER when no line has a waiting driver, ACTIVE_BOOKING when
     *                           the passenger is already on another ride
     */
    public function dispatchScheduled(ScheduledRide $ride): Booking
    {
        $passenger = $ride->passenger;
        if (Booking::where('passenger_id', $passenger->id)->whereIn('status', self::ACTIVE_BOOKING_STATUSES)->exists()) {
            throw new DispatchException(DispatchException::ACTIVE_BOOKING, 'You were already on another ride.');
        }

        $base = [
            'passenger_id' => $passenger->id,
            'scheduled_ride_id' => $ride->id,
            'trip_type' => 'IRIDE',
            'pickup_location' => $ride->pickupPoint(),
            'dropoff_location' => $ride->dropoffPoint(),
            'pickup_address' => $ride->pickup_address,
            'dropoff_address' => $ride->dropoff_address,
            'has_baggage' => $ride->has_baggage,
            'assistance' => Assistance::normalize($ride->assistance),
            'pickup_note' => $ride->pickup_note,
            'origin_risk_score' => 0,
            'boarding_pin' => self::boardingPin(),
            'share_token' => Str::random(64),
        ];

        $driver = $ride->driver_id ? $ride->driver : null;
        $vehicle = $driver?->vehicles()->where('is_active', true)->latest()->first();
        $busy = $driver && Trip::where('driver_id', $driver->id)->whereIn('status', ['ASSIGNED', 'DRIVER_ARRIVED', 'IN_PROGRESS'])->exists();
        if ($driver && $vehicle && ! $busy && $driver->driverProfile?->verification_status === 'APPROVED') {
            $booking = DB::transaction(function () use ($ride, $base, $passenger, $driver, $vehicle) {
                $trip = Trip::create(['toda_id' => $ride->toda_id, 'terminal_id' => null, 'driver_id' => $driver->id, 'vehicle_id' => $vehicle->id, 'trip_type' => 'IRIDE', 'status' => 'ASSIGNED']);
                [$booking] = $this->createPricedBooking($ride->toda_id, $base + ['status' => 'ACCEPTED', 'trip_id' => $trip->id], $passenger, 'CASH');

                return $booking;
            });
            // A driver waiting in a line leaves it for this ride, like after accepting an offer.
            $slot = TerminalQueue::where('driver_id', $driver->id)->whereIn('status', ['WAITING'])->first();
            if ($slot) {
                $this->queue->removeFromQueue($slot, 'TRIP_DEPARTED', "Booked ride {$booking->id}.", 'ON_TRIP', ['WAITING']);
                TerminalQueueUpdated::safeDispatch($slot->terminal_id, 'scheduled_ride');
            }
            BookingDispatchUpdated::safeDispatch($booking->fresh(), 'ACCEPTED', "{$driver->full_name} is on the way for your booked ride.");
            // The passenger's push comes from ScheduledRideService.
            rescue(fn () => app(RidePushService::class)->bookedRideStarted($booking, $driver), report: true);

            return $booking;
        }

        return $this->countingMisses($ride->toda_id, fn () => $this->offerToQueue(
            $this->nearestTerminalForArea($ride->toda, $ride->pickupPoint()), $base, $passenger, 'CASH')['booking']);
    }

    /**
     * Phase 21: a ride booked for someone without the app (a walk-in at the terminal, a phoned-in
     * hotline call, or a text message). It is booked on the TODA's walk-in account, paid in cash,
     * and offered to the given terminal's line like any iRide. The rider's name and phone number
     * ride along on the booking. There is no origin check: a dispatcher or the rider's own phone
     * number vouches for the request.
     *
     * @param  array<string, mixed>  $base  booking attributes (locations, addresses, channel, contact)
     *
     * @throws DispatchException NO_DRIVER when no driver is waiting at the terminal
     */
    public function dispatchAssisted(User $account, array $base, Terminal $terminal): Booking
    {
        return $this->countingMisses($terminal->toda_id, fn () => $this->offerToQueue($terminal, $base + [
            'passenger_id' => $account->id,
            'trip_type' => 'IRIDE',
            'origin_risk_score' => 0,
            'boarding_pin' => self::boardingPin(),
            'share_token' => Str::random(64),
        ], $account, 'CASH')['booking']);
    }

    /** Phase 21: the nearest terminal of one TODA with a waiting driver (for phoned-in bookings). */
    public function nearestTodaTerminalWithDriver(string $todaId, Point $pickup): Terminal
    {
        return $this->countingMisses($todaId, fn () => $this->nearestTerminalWithDriver($pickup, [], $todaId));
    }

    /** Offers the booking to the first WAITING driver at the terminal, under the queue lock. */
    private function offerToQueue(Terminal $terminal, array $base, User $passenger, string $paymentMethod): array
    {
        try {
            [$booking, $quote, $offer] = Cache::lock("lock:terminal_queue:{$terminal->id}", 10)->block(5, fn () => DB::transaction(function () use ($terminal, $base, $passenger, $paymentMethod) {
                $hold = $this->holdsForTagged($terminal->toda_id, $base['assistance'] ?? null);
                $slot = $this->nextSlot(TerminalQueue::where('terminal_id', $terminal->id)->where('status', 'WAITING'), $base['assistance'] ?? null, $hold);
                // Phase 36.3: drivers are in line but none is tagged yet, so the ride waits for one.
                $waits = ! $slot && $hold && TerminalQueue::where('terminal_id', $terminal->id)->where('status', 'WAITING')->exists();
                if (! $slot && ! $waits) {
                    throw new DispatchException(DispatchException::NO_DRIVER, "No tricycle is waiting at {$terminal->name} right now. Try again in a few minutes.");
                }

                [$booking, $quote] = $this->createPricedBooking($terminal->toda_id, $base + ['status' => 'PENDING'], $passenger, $paymentMethod);
                $offer = null;
                if ($slot) {
                    $slot->update(['status' => 'OFFERED']);
                    $offer = DispatchLog::create(['booking_id' => $booking->id, 'driver_id' => $slot->driver_id, 'offered_at' => now()]);
                }

                return [$booking, $quote, $offer];
            }));
        } catch (LockTimeoutException) {
            throw new DispatchException(DispatchException::NO_DRIVER, 'The terminal queue is busy. Try again in a moment.');
        }

        if ($offer) {
            $this->announceOffer($offer->setRelation('booking', $booking), $terminal->id);
        } else {
            RetryAssistedDispatchJob::later($booking->id, $terminal->id);
        }

        return ['booking' => $booking, 'quote' => $quote, 'dispatch' => $this->dispatchSummary($booking)];
    }

    /**
     * The driver to offer a ride to: first in line, except that a passenger who needs help
     * (Phase 27) goes to the first driver in line whose TODA tagged them as able to give it.
     * With no such driver, the first in line still gets it and sees what is needed.
     *
     * Phase 36.3: while $hold (a wheelchair ride still within its wait), a driver tagged for the
     * wheelchair will do even without the other tags, and with none in line nobody gets it yet.
     */
    private function nextSlot(Builder $waiting, ?array $needs, bool $hold = false): ?TerminalQueue
    {
        if (! $needs) {
            return $waiting->orderBy('queue_position')->lockForUpdate()->first();
        }
        $slots = $waiting->orderBy('queue_position')->lockForUpdate()->get();
        $ids = $slots->pluck('driver_id');
        $match = Assistance::firstMatchingDriver($ids, $needs)
            ?? ($hold ? Assistance::firstMatchingDriver($ids, array_values(array_intersect($needs, Assistance::WAITS_FOR_TAGGED))) : null);

        return $match ? $slots->firstWhere('driver_id', $match) : ($hold ? null : $slots->first());
    }

    /**
     * Phase 36.3: whether a ride with these needs, booked at $since (now for a new one), still
     * waits for a tagged driver: it needs a wheelchair, the wait is on and not over, and the TODA
     * has a driver tagged for it (with none, waiting would only delay the ride).
     */
    private function holdsForTagged(string $todaId, ?array $needs, ?CarbonInterface $since = null): bool
    {
        $waitsFor = array_values(array_intersect($needs ?? [], Assistance::WAITS_FOR_TAGGED));
        $wait = self::assistWaitSeconds();
        if (! $waitsFor || $wait <= 0 || ($since && $since->lte(now()->subSeconds($wait)))) {
            return false;
        }

        return Assistance::todaHasTaggedDriver($todaId, $waitsFor);
    }

    /** Phase 36.3: seconds a wheelchair ride waits for a tagged driver; 0 sends it to the first in line. */
    public static function assistWaitSeconds(): int
    {
        return max(0, (int) (SystemConfiguration::where('key', 'DISPATCH_WHEELCHAIR_WAIT_SECONDS')->value('value') ?? self::DEFAULT_ASSIST_WAIT_SECONDS));
    }

    /**
     * Phase 36.3: a ride waiting for a tagged driver looks at the line again (RetryAssistedDispatchJob
     * and the offer sweep). Does nothing once it has a driver, an open offer or was cancelled.
     */
    public function retryWaiting(Booking $booking, ?string $terminalId = null): void
    {
        $booking->refresh();
        if ($booking->status !== 'PENDING' || $booking->trip_id || $booking->dispatchLogs()->whereNull('outcome')->exists()) {
            return;
        }
        $this->reoffer($booking, $terminalId ?? $this->lastTerminalOf($booking));
    }

    /** The terminal of the last driver offered this booking, if any. */
    private function lastTerminalOf(Booking $booking): ?string
    {
        $driverId = $booking->dispatchLogs()->latest('offered_at')->value('driver_id');

        return $driverId ? TerminalQueue::where('driver_id', $driverId)->latest('joined_at')->value('terminal_id') : null;
    }

    /**
     * Sends the offer to the driver and starts its 20-second clock. Phase 40.4: when the driver's
     * app has gone quiet, the offer is also texted and the clock is the longer SMS one.
     */
    private function announceOffer(DispatchLog $offer, string $terminalId): void
    {
        DispatchOfferSent::safeDispatch($offer);
        TerminalQueueUpdated::safeDispatch($terminalId, 'offer_sent');
        rescue(fn () => app(SmsOfferService::class)->sendIfAppSilent($offer), false);
        // After the SMS check, which can give the driver longer to answer.
        rescue(fn () => app(RidePushService::class)->offer($offer), report: true);
        CheckDriverOfferTimeoutJob::dispatch($offer->id)->delay(now()->addSeconds(SmsOfferService::secondsToAnswer($offer)));
    }

    public function offerHasExpired(DispatchLog $offer): bool
    {
        return $offer->offered_at->lte(now()->subSeconds(SmsOfferService::secondsToAnswer($offer)));
    }

    /** POST /driver/offers/{offer}/decline: treated like a timeout, without waiting the 20 seconds. */
    public function declineOffer(User $driver, DispatchLog $offer): void
    {
        if ($offer->driver_id !== $driver->id || ! $this->expireOffer($offer, 'DECLINED')) {
            throw new DispatchException(DispatchException::OFFER_UNAVAILABLE, 'This ride offer is no longer available.');
        }
    }

    /**
     * Task 6.2: closes an unanswered offer (TIMEOUT or DECLINED), sends that driver to the
     * back of the line and offers the booking to the next waiting driver. After
     * MAX_OFFER_ATTEMPTS drivers, or when nobody is waiting, the booking is cancelled.
     *
     * @return bool false when the offer was already answered
     */
    public function expireOffer(DispatchLog $offer, string $outcome): bool
    {
        $closed = DB::transaction(function () use ($offer, $outcome) {
            $locked = DispatchLog::whereKey($offer->id)->lockForUpdate()->first();
            if (! $locked || $locked->outcome !== null) {
                return false;
            }
            $locked->update(['outcome' => $outcome, 'responded_at' => $outcome === 'DECLINED' ? now() : null]);

            return true;
        });
        if (! $closed) {
            return false;
        }

        // The outcome is committed, so nothing below may throw: a job retry or the sweep would
        // skip this offer and leave the booking PENDING with no driver.
        $slot = TerminalQueue::where('driver_id', $offer->driver_id)->where('status', 'OFFERED')->first();
        if ($slot) {
            $this->demoteAfterOffer($slot, $outcome);
        }

        $booking = $offer->booking()->first();
        if ($booking?->status === 'PENDING') {
            $this->reoffer($booking, $slot?->terminal_id);
        }

        return true;
    }

    /**
     * Sends a driver whose offer closed to the back of the line. When the terminal queue is
     * too busy to lock, the slot stays OFFERED and expireStaleOffers() demotes it later.
     */
    private function demoteAfterOffer(TerminalQueue $slot, string $outcome): void
    {
        $declined = $outcome === 'DECLINED';

        try {
            $this->queue->demoteToBack($slot, $declined ? 'OFFER_DECLINED' : 'OFFER_TIMEOUT',
                $declined ? 'Declined a ride offer.' : 'Did not answer a ride offer within '.DispatchOfferSent::OFFER_SECONDS.' seconds.');
        } catch (LockTimeoutException) {
            return;
        }
        TerminalQueueUpdated::safeDispatch($slot->terminal_id, 'offer_expired');
    }

    /**
     * Sweep for offers whose delayed job never ran (no queue worker, or it ran early), and
     * for drivers left OFFERED after their offer closed because the queue was busy.
     */
    public function expireStaleOffers(): int
    {
        $stale = DispatchLog::whereNull('outcome')->where('offered_at', '<=', now()->subSeconds(DispatchOfferSent::OFFER_SECONDS))->get()
            ->filter(fn (DispatchLog $o) => $this->offerHasExpired($o));
        $expired = $stale->filter(fn (DispatchLog $o) => $this->expireOffer($o, 'TIMEOUT'))->count();

        TerminalQueue::where('status', 'OFFERED')->get()->each(function (TerminalQueue $slot) {
            // Only a TIMEOUT or DECLINED latest offer means the driver was never demoted; an ACCEPTED
            // one is moments from ON_TRIP, and an open one is still waiting for its answer.
            $latest = DispatchLog::where('driver_id', $slot->driver_id)->latest('offered_at')->first();
            if (in_array($latest?->outcome, ['TIMEOUT', 'DECLINED'], true)) {
                $this->demoteAfterOffer($slot, $latest->outcome);
            } elseif ($latest?->outcome === 'PASSENGER_CANCELLED') {
                $this->restoreAfterCancel($slot);
            }
        });

        // Phase 36.3: wheelchair rides waiting for a tagged driver whose retry job was lost.
        Booking::where('status', 'PENDING')->whereNull('trip_id')->whereJsonContains('assistance', 'WHEELCHAIR')
            ->where('created_at', '>=', now()->subSeconds(self::assistWaitSeconds() + 600))
            ->where('updated_at', '<=', now()->subSeconds(self::ASSIST_RETRY_SECONDS * 2))
            ->whereDoesntHave('dispatchLogs', fn ($q) => $q->whereNull('outcome')->orWhere('offered_at', '>', now()->subSeconds(self::ASSIST_RETRY_SECONDS * 2)))
            ->get()->each(fn (Booking $b) => $this->retryWaiting($b));

        return $expired;
    }

    /** Offers a still-PENDING booking to the next driver who has not already passed on it. */
    private function reoffer(Booking $booking, ?string $terminalId): void
    {
        $tried = $booking->dispatchLogs()->pluck('driver_id')->all();
        if (count($tried) >= self::MAX_OFFER_ATTEMPTS) {
            $this->cancelUnassigned($booking, 'No driver accepted your ride. Please book again.');

            return;
        }

        // The same terminal first; iRide and en-route shared rides may also try the nearest other terminal.
        $terminals = array_values(array_unique(array_filter([
            $terminalId,
            $booking->trip_type === 'WERIDE' ? null : rescue(fn () => $this->nearestTerminalForArea(
                app(TodaAreaService::class)->todaAtOrFail($booking->pickup_location), $booking->pickup_location, $tried)->id, null, false),
        ])));

        $needs = $booking->assistance;
        $waiting = false;
        foreach ($terminals as $id) {
            $hold = $this->holdsForTagged((string) Terminal::whereKey($id)->value('toda_id'), $needs, $booking->created_at);
            $waiting = $waiting || $hold;
            try {
                $offer = Cache::lock("lock:terminal_queue:{$id}", 10)->block(5, fn () => DB::transaction(function () use ($id, $booking, $tried, $hold, $needs) {
                    $slot = $this->nextSlot(TerminalQueue::where('terminal_id', $id)->where('status', 'WAITING')->whereNotIn('driver_id', $tried), $needs, $hold);
                    if (! $slot || Booking::whereKey($booking->id)->lockForUpdate()->value('status') !== 'PENDING'
                        || DispatchLog::where('booking_id', $booking->id)->whereNull('outcome')->exists()) {
                        return null;
                    }
                    $slot->update(['status' => 'OFFERED']);

                    return DispatchLog::create(['booking_id' => $booking->id, 'driver_id' => $slot->driver_id, 'offered_at' => now()]);
                }));
            } catch (LockTimeoutException) {
                continue;   // this terminal's queue is busy; try the next one, then cancel
            }

            if ($offer) {
                $this->announceOffer($offer->setRelation('booking', $booking), $id);
                BookingDispatchUpdated::safeDispatch($booking, 'REOFFERED', 'Finding you another driver.');

                return;
            }
        }

        // Phase 36.3: still within the wheelchair wait, so look again shortly instead of giving up.
        if ($waiting) {
            RetryAssistedDispatchJob::later($booking->id, $terminals[0] ?? null);

            return;
        }
        // Another run may have just sent an offer; only a booking still without one is cancelled.
        $fresh = $booking->fresh();
        if ($fresh?->status !== 'PENDING' || $fresh->trip_id || $fresh->dispatchLogs()->whereNull('outcome')->exists()) {
            return;
        }

        $this->cancelUnassigned($booking, 'No tricycle is available right now. Please book again in a few minutes.');
    }

    private function cancelUnassigned(Booking $booking, string $message): void
    {
        DB::transaction(function () use ($booking) {
            $booking->update(['status' => 'CANCELLED']);
            $booking->payments()->where('status', 'PENDING')->update(['status' => 'FAILED']);
            app(PitakaService::class)->release($booking);   // Phase 45.5
        });
        DispatchMiss::record($booking->toda_id, DispatchMiss::NONE_ACCEPTED, $booking->id);
        BookingDispatchUpdated::safeDispatch($booking->fresh(), 'CANCELLED', $message);
        rescue(fn () => app(RidePushService::class)->noDriver($booking), report: true);
    }

    /**
     * The passenger cancels a booking that no driver has accepted yet. Free: nothing is charged and
     * no penalty applies. An offer still open is closed, and the driver who had it goes back to
     * WAITING in the same place in line (it was not their fault). Locks the open offer first, as
     * acceptOffer() does, so a driver accepting at the same moment either wins or is refused.
     */
    public function cancelByPassenger(Booking $booking): void
    {
        $closed = DB::transaction(function () use ($booking) {
            $offers = DispatchLog::where('booking_id', $booking->id)->whereNull('outcome')->lockForUpdate()->get();
            $locked = Booking::whereKey($booking->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'PENDING' || $locked->trip_id) {
                throw new DispatchException(DispatchException::CANNOT_CANCEL, 'A driver already took this ride. Ask the driver if you no longer need it.', 409);
            }
            $offers->each->update(['outcome' => 'PASSENGER_CANCELLED', 'responded_at' => now()]);
            $locked->update(['status' => 'CANCELLED']);
            $locked->payments()->where('status', 'PENDING')->update(['status' => 'FAILED']);
            app(PitakaService::class)->release($locked);   // Phase 45.5

            return $offers;
        });

        foreach ($closed as $offer) {
            DispatchOfferWithdrawn::safeDispatch($offer->driver_id, $offer->id);
            $slot = TerminalQueue::where('driver_id', $offer->driver_id)->where('status', 'OFFERED')->first();
            if ($slot) {
                $this->restoreAfterCancel($slot);
            }
        }
        BookingDispatchUpdated::safeDispatch($booking->fresh(), 'CANCELLED', 'You cancelled this booking. You were not charged.');
    }

    /** Back to WAITING, same position. When the queue is busy, expireStaleOffers() does it later. */
    private function restoreAfterCancel(TerminalQueue $slot): void
    {
        try {
            Cache::lock("lock:terminal_queue:{$slot->terminal_id}", 10)->block(5, fn () => TerminalQueue::whereKey($slot->id)->where('status', 'OFFERED')->update(['status' => 'WAITING']));
        } catch (LockTimeoutException) {
            return;
        }
        TerminalQueueUpdated::safeDispatch($slot->terminal_id, 'offer_withdrawn');
    }

    /** Adds a pooled booking to a trip that still has a free seat. */
    private function joinTrip(Trip $trip, array $base, User $passenger, string $paymentMethod): array
    {
        [$booking, $quote, $seated] = DB::transaction(function () use ($trip, $base, $passenger, $paymentMethod) {
            Trip::whereKey($trip->id)->lockForUpdate()->first();
            $seated = $this->seatedCount($trip);
            if ($seated >= self::capacity(Town::ofToda($trip->toda_id))) {
                throw new DispatchException(DispatchException::NO_DRIVER, 'That shared tricycle just filled up. Please book again.');
            }

            [$booking, $quote] = $this->createPricedBooking($trip->toda_id, $base + ['status' => 'ACCEPTED', 'trip_id' => $trip->id], $passenger, $paymentMethod);

            return [$booking, $quote, $seated + 1];
        });

        PassengerJoinedTrip::safeDispatch($booking, $trip->driver_id, $seated);
        rescue(fn () => app(RidePushService::class)->joined($booking, $trip->driver_id), report: true);
        app(RidePaymentService::class)->onAccepted($booking);

        return ['booking' => $booking, 'quote' => $quote, 'dispatch' => $this->dispatchSummary($booking)];
    }

    /** @return array{0: Booking, 1: FareQuote} */
    private function createPricedBooking(string $todaId, array $attributes, User $passenger, string $paymentMethod): array
    {
        $reward = Arr::pull($attributes, 'reward');
        $errand = Arr::pull($attributes, 'errand');
        // Phase 28: no bookings in a town still being set up or paused; errand fees follow the town.
        $town = DB::table('todas')->where('id', $todaId)->value('lgu_municipality');
        if (! Town::isOpen($town)) {
            throw new DispatchException(DispatchException::TOWN_NOT_OPEN, Town::closedMessage($town), 422);
        }
        if ($errand) {
            app(ErrandService::class)->assertWithinTodaLimit($errand, $todaId);   // Phase 38.3
            $errand['errand_fee'] = app(ErrandService::class)->fee($errand['kind'], $town);
        }
        $quote = $this->fares->calculateFare($todaId, $attributes['trip_type'], $attributes['pickup_location'], $attributes['dropoff_location'], now(), $passenger);
        $rewards = app(RewardService::class);
        [$off, $points, $voucher] = $reward ? $rewards->price($passenger, $reward, $quote->total, $todaId) : [0.0, 0, null];
        // Phase 24: the errand fee is added to the fare (rewards come off the ride part only).
        $pay = round($quote->total - $off + (float) ($errand['errand_fee'] ?? 0), 2);

        $booking = DB::transaction(function () use ($todaId, $attributes, $quote, $off, $points, $voucher, $pay, $passenger, $paymentMethod, $rewards, $errand) {
            $booking = Booking::create($attributes + [
                'toda_id' => $todaId,
                'calculated_fare' => $pay,
                'discount_type' => $quote->discountType,
                'discount_amount_applied' => $quote->discountAmount,
                'reward_discount' => $off,
                'reward_points' => $points,
                'voucher_id' => $voucher?->id,
            ]);
            $rewards->hold($booking, $points, $voucher);
            if ($errand) {
                app(ErrandService::class)->attach($booking, $errand);
            }
            Payment::create(['booking_id' => $booking->id, 'passenger_id' => $passenger->id, 'amount' => $pay, 'payment_method' => $paymentMethod, 'status' => 'PENDING']);
            // Phase 45.5: the fare is set aside in Pitaka now, or the booking is refused (PitakaException).
            if ($paymentMethod === 'PITAKA') {
                app(PitakaService::class)->hold($booking, $pay);
            }

            return $booking;
        });

        return [$booking, $quote];
    }

    /**
     * The driver accepts: a trip is created with their active tricycle, the booking is
     * ACCEPTED and the driver leaves the line (ON_TRIP; everyone behind moves up).
     */
    public function acceptOffer(User $driver, DispatchLog $offer): Trip
    {
        $booking = $offer->booking;
        $slot = TerminalQueue::where('driver_id', $driver->id)->where('status', 'OFFERED')->first();
        $expired = $offer->offered_at->lt(now()->subSeconds(SmsOfferService::secondsToAnswer($offer) + self::OFFER_GRACE_SECONDS));

        if ($offer->driver_id !== $driver->id || $offer->outcome !== null || $booking?->status !== 'PENDING' || ! $slot || $expired) {
            throw new DispatchException(DispatchException::OFFER_UNAVAILABLE, 'This ride offer is no longer available.');
        }

        $vehicle = $driver->vehicles()->where('is_active', true)->latest()->first()
            ?? throw new DispatchException(DispatchException::NO_VEHICLE, 'Register your tricycle before accepting rides.', 422);

        $trip = DB::transaction(function () use ($offer, $booking, $slot, $driver, $vehicle) {
            $locked = DispatchLog::whereKey($offer->id)->lockForUpdate()->first();
            if ($locked->outcome !== null) {
                throw new DispatchException(DispatchException::OFFER_UNAVAILABLE, 'This ride offer is no longer available.');
            }
            $locked->update(['outcome' => 'ACCEPTED', 'responded_at' => now()]);

            $terminal = $slot->terminal;
            $trip = Trip::create([
                'toda_id' => $terminal->toda_id,
                'terminal_id' => $terminal->id,
                'driver_id' => $driver->id,
                'vehicle_id' => $vehicle->id,
                'trip_type' => $booking->trip_type,
                'status' => 'ASSIGNED',
            ]);
            $booking->update(['trip_id' => $trip->id, 'status' => 'ACCEPTED']);

            return $trip;
        });

        $this->queue->removeFromQueue($slot, 'TRIP_DEPARTED', "Accepted booking {$booking->id}.", 'ON_TRIP', ['OFFERED']);
        TerminalQueueUpdated::safeDispatch($slot->terminal_id, 'offer_accepted');
        BookingDispatchUpdated::safeDispatch($booking->fresh(), 'ACCEPTED', "{$driver->full_name} accepted your ride and is on the way.");
        rescue(fn () => app(RidePushService::class)->accepted($booking->fresh()), report: true);
        // Phase 33.3: a GCash / Maya ride is paid now that a driver has it.
        app(RidePaymentService::class)->onAccepted($booking->fresh());

        return $trip;
    }

    /** Status the passenger app shows right after booking. */
    public function dispatchSummary(Booking $booking): array
    {
        $booking->loadMissing('trip.driver:id,full_name', 'trip.vehicle:id,plate_number');
        $offer = $booking->dispatchLogs()->whereNull('outcome')->latest('offered_at')->first();

        return [
            'mode' => $booking->trip_id ? 'JOINED_TRIP' : ($offer ? 'OFFER_SENT' : 'SEARCHING'),
            'trip_id' => $booking->trip_id,
            'driver' => $booking->trip ? ['full_name' => $booking->trip->driver?->full_name, 'plate_number' => $booking->trip->vehicle?->plate_number] : null,
            'offer_expires_in' => $offer ? max(0, SmsOfferService::secondsToAnswer($offer) - (int) $offer->offered_at->diffInSeconds(now(), true)) : null,
            'passengers_on_trip' => $booking->trip ? $this->seatedCount($booking->trip) : null,
            // Phase 36.3: no offer yet because the ride is waiting for a driver tagged for a wheelchair.
            'waiting_for_help' => $booking->status === 'PENDING' && ! $booking->trip_id && ! $offer
                && (bool) array_intersect($booking->assistance ?? [], Assistance::WAITS_FOR_TAGGED),
        ];
    }

    /** Uniform random 4-digit PIN, "0000" to "9999". */
    public static function boardingPin(): string
    {
        return str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    /** Phase 35.5: a town's own passenger cap wins over the system setting. */
    public static function capacity(?string $town = null): int
    {
        return max(1, (int) (Town::setting($town, 'STANDARD_PASSENGER_CAPACITY') ?? SystemConfiguration::where('key', 'STANDARD_PASSENGER_CAPACITY')->value('value') ?? 3));
    }

    /** Whether a pooled trip still has a free seat, by its town's cap. */
    private function hasSeat(Trip $trip): bool
    {
        return $this->seatedCount($trip) < self::capacity(Town::ofToda($trip->toda_id));
    }

    private function seatedCount(Trip $trip): int
    {
        return Booking::where('trip_id', $trip->id)->whereIn('status', self::SEATED_STATUSES)->count();
    }

    /**
     * Nearest active terminal (within MAX_DISPATCH_METERS) with at least one WAITING driver.
     *
     * @param  list<string>  $excludeDrivers  drivers who already passed on this booking
     */
    /**
     * TODA areas: the nearest terminal with a waiting driver of the TODA whose area holds the
     * pickup. Only when that TODA has nobody waiting, and it lets neighbours help, does the ride
     * go to the nearest terminal of another TODA in the same town.
     */
    private function nearestTerminalForArea(Toda $toda, Point $pickup, array $excludeDrivers = []): Terminal
    {
        $id = $this->nearestWaitingTerminalId($pickup, [$toda->id], $excludeDrivers);
        $neighbors = $id ? [] : app(TodaAreaService::class)->neighborIds($toda);
        $id ??= $neighbors ? $this->nearestWaitingTerminalId($pickup, $neighbors, $excludeDrivers) : null;

        return Terminal::find($id) ?? throw new DispatchException(DispatchException::NO_DRIVER,
            "No {$toda->name} tricycle is free right now. Try again in a few minutes.");
    }

    /** One TODA's own nearest terminal with a waiting driver (bookings a TODA makes for its own riders). */
    private function nearestTerminalWithDriver(Point $pickup, array $excludeDrivers, string $todaId): Terminal
    {
        return Terminal::find($this->nearestWaitingTerminalId($pickup, [$todaId], $excludeDrivers))
            ?? throw new DispatchException(DispatchException::NO_DRIVER, 'No tricycles are available near you right now. Try again in a few minutes.');
    }

    /** @param  list<string>  $todaIds */
    private function nearestWaitingTerminalId(Point $pickup, array $todaIds, array $excludeDrivers): ?string
    {
        return DB::table('terminals')
            ->selectRaw('terminals.id, ST_Distance_Sphere(terminals.location, ST_SRID(Point(?, ?), 4326)) AS meters', [$pickup->longitude, $pickup->latitude])
            ->where('terminals.is_active', true)->where('terminals.is_delete', 0)
            ->whereIn('terminals.toda_id', $todaIds)
            ->whereExists(fn ($q) => $q->from('terminal_queues')->whereColumn('terminal_queues.terminal_id', 'terminals.id')
                ->where('terminal_queues.status', 'WAITING')->where('terminal_queues.is_delete', 0)
                ->when($excludeDrivers, fn ($w) => $w->whereNotIn('terminal_queues.driver_id', $excludeDrivers)))
            ->havingRaw('meters <= ?', [self::MAX_DISPATCH_METERS])
            ->orderBy('meters')->value('id');
    }

    /** WERIDE: the terminal the passenger is at, if it belongs to the area's TODA (or a neighbour it allows). */
    private function terminalAt(Point $pickup, Toda $toda): Terminal
    {
        $id = DB::table('terminals')
            ->selectRaw('id, ST_Distance_Sphere(location, ST_SRID(Point(?, ?), 4326)) AS meters', [$pickup->longitude, $pickup->latitude])
            ->where('is_active', true)->where('is_delete', 0)
            ->whereIn('toda_id', [$toda->id, ...app(TodaAreaService::class)->neighborIds($toda)])
            ->havingRaw('meters <= ?', [self::TERMINAL_POOL_RADIUS_METERS])
            ->orderBy('meters')->value('id');

        return Terminal::find($id) ?? throw new DispatchException(DispatchException::NOT_AT_TERMINAL,
            'Shared terminal rides (weRide) start at a TODA terminal. Go to the terminal, or book iRide or an en-route shared ride.', 422);
    }

    /** WERIDE: a tricycle at this terminal that is still loading and has a free seat. */
    private function openTerminalPool(Terminal $terminal): ?Trip
    {
        return Trip::where('terminal_id', $terminal->id)->where('trip_type', 'WERIDE')
            ->whereIn('status', ['ASSIGNED', 'DRIVER_ARRIVED'])->whereNull('started_at')
            ->oldest()->get()
            ->first(fn (Trip $t) => $this->hasSeat($t));
    }

    /**
     * WERIDE_SHARED: an IN_PROGRESS shared trip with a free seat whose driver is near the
     * new pickup and whose route heads the same way (within 30 degrees).
     */
    private function matchingSharedTrip(Point $pickup, Point $dropoff, Toda $toda): ?Trip
    {
        $heading = self::bearing($pickup, $dropoff);

        // TODA areas: a passing tricycle may only pick up in its own TODA's area (or a neighbour's that allows it).
        return Trip::with(['bookings' => fn ($q) => $q->oldest()])->where('trip_type', 'WERIDE_SHARED')->where('status', 'IN_PROGRESS')
            ->whereIn('toda_id', [$toda->id, ...app(TodaAreaService::class)->neighborIds($toda)])->get()
            ->filter(fn (Trip $t) => $this->hasSeat($t))
            ->map(function (Trip $t) use ($pickup, $heading) {
                $first = $t->bookings->first();
                $ping = json_decode((string) rescue(fn () => Redis::get(sprintf(TerminalQueueService::LOCATION_KEY, $t->driver_id)), null, false), true);
                if (! $first || ! isset($ping['lat'], $ping['lng'])) {
                    return null;   // without a live position the corridor cannot be checked
                }
                $driverAt = new Point((float) $ping['lat'], (float) $ping['lng'], 4326);
                $distance = $this->fares->distanceMeters($driverAt, $pickup);
                $diff = self::headingDifference($heading, self::bearing($first->pickup_location, $first->dropoff_location));

                return $distance <= self::SHARED_PICKUP_RADIUS_METERS && $diff <= self::SHARED_MAX_HEADING_DIFF_DEGREES
                    ? ['trip' => $t, 'distance' => $distance] : null;
            })
            ->filter()->sortBy('distance')->first()['trip'] ?? null;
    }

    /** Initial compass bearing from one point to another, 0-360 degrees. */
    public static function bearing(Point $from, Point $to): float
    {
        [$lat1, $lat2] = [deg2rad($from->latitude), deg2rad($to->latitude)];
        $dLng = deg2rad($to->longitude - $from->longitude);
        $y = sin($dLng) * cos($lat2);
        $x = cos($lat1) * sin($lat2) - sin($lat1) * cos($lat2) * cos($dLng);

        return fmod(rad2deg(atan2($y, $x)) + 360, 360);
    }

    public static function headingDifference(float $a, float $b): float
    {
        $diff = abs($a - $b);

        return $diff > 180 ? 360 - $diff : $diff;
    }
}
