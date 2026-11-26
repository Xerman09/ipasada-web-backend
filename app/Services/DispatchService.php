<?php

namespace App\Services;

use App\Events\DispatchOfferSent;
use App\Events\PassengerJoinedTrip;
use App\Events\TerminalQueueUpdated;
use App\Exceptions\DispatchException;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\Payment;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Trip;
use App\Models\User;
use App\Services\Fare\FareQuote;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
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

        $type = $data['trip_type'];
        $pickup = new Point((float) $data['pickup_latitude'], (float) $data['pickup_longitude'], 4326);
        $dropoff = new Point((float) $data['dropoff_latitude'], (float) $data['dropoff_longitude'], 4326);
        $booker = new Point((float) $data['booker_latitude'], (float) $data['booker_longitude'], 4326);

        $assessment = $this->origin->assess($passenger, $pickup, $booker, (float) $data['gps_accuracy_meters'], (bool) $data['is_mock_gps']);
        $this->origin->enforcePaymentRequirement($passenger, $assessment, $data['payment_method']);

        $base = [
            'passenger_id' => $passenger->id,
            'trip_type' => $type,
            'pickup_location' => $pickup,
            'dropoff_location' => $dropoff,
            'pickup_address' => $data['pickup_address'] ?? null,
            'dropoff_address' => $data['dropoff_address'] ?? null,
            ...collect($assessment->toArray())->except('risk_factors')->all(),
            'boarding_pin' => self::boardingPin(),
            'share_token' => Str::random(64),
        ];

        // Pooled rides first try to join a trip that has a free seat.
        $trip = match ($type) {
            'WERIDE' => $this->openTerminalPool($this->terminalAt($pickup)),
            'WERIDE_SHARED' => $this->matchingSharedTrip($pickup, $dropoff),
            default => null,
        };

        if ($trip) {
            return $this->joinTrip($trip, $base, $passenger, $data['payment_method']);
        }

        $terminal = $type === 'WERIDE' ? $this->terminalAt($pickup) : $this->nearestTerminalWithDriver($pickup);

        return $this->offerToQueue($terminal, $base, $passenger, $data['payment_method']);
    }

    /** Offers the booking to the first WAITING driver at the terminal, under the queue lock. */
    private function offerToQueue(Terminal $terminal, array $base, User $passenger, string $paymentMethod): array
    {
        try {
            [$booking, $quote, $offer] = Cache::lock("lock:terminal_queue:{$terminal->id}", 10)->block(5, fn () => DB::transaction(function () use ($terminal, $base, $passenger, $paymentMethod) {
                $slot = TerminalQueue::where('terminal_id', $terminal->id)->where('status', 'WAITING')
                    ->orderBy('queue_position')->lockForUpdate()->first()
                    ?? throw new DispatchException(DispatchException::NO_DRIVER, "No tricycle is waiting at {$terminal->name} right now. Try again in a few minutes.");

                [$booking, $quote] = $this->createPricedBooking($terminal->toda_id, $base + ['status' => 'PENDING'], $passenger, $paymentMethod);
                $slot->update(['status' => 'OFFERED']);
                $offer = DispatchLog::create(['booking_id' => $booking->id, 'driver_id' => $slot->driver_id, 'offered_at' => now()]);

                return [$booking, $quote, $offer];
            }));
        } catch (LockTimeoutException) {
            throw new DispatchException(DispatchException::NO_DRIVER, 'The terminal queue is busy. Try again in a moment.');
        }

        DispatchOfferSent::safeDispatch($offer->setRelation('booking', $booking));
        TerminalQueueUpdated::safeDispatch($terminal->id, 'offer_sent');

        return ['booking' => $booking, 'quote' => $quote, 'dispatch' => $this->dispatchSummary($booking)];
    }

    /** Adds a pooled booking to a trip that still has a free seat. */
    private function joinTrip(Trip $trip, array $base, User $passenger, string $paymentMethod): array
    {
        [$booking, $quote, $seated] = DB::transaction(function () use ($trip, $base, $passenger, $paymentMethod) {
            Trip::whereKey($trip->id)->lockForUpdate()->first();
            $seated = $this->seatedCount($trip);
            if ($seated >= self::capacity()) {
                throw new DispatchException(DispatchException::NO_DRIVER, 'That shared tricycle just filled up. Please book again.');
            }

            [$booking, $quote] = $this->createPricedBooking($trip->toda_id, $base + ['status' => 'ACCEPTED', 'trip_id' => $trip->id], $passenger, $paymentMethod);

            return [$booking, $quote, $seated + 1];
        });

        PassengerJoinedTrip::safeDispatch($booking, $trip->driver_id, $seated);

        return ['booking' => $booking, 'quote' => $quote, 'dispatch' => $this->dispatchSummary($booking)];
    }

    /** @return array{0: Booking, 1: FareQuote} */
    private function createPricedBooking(string $todaId, array $attributes, User $passenger, string $paymentMethod): array
    {
        $quote = $this->fares->calculateFare($todaId, $attributes['trip_type'], $attributes['pickup_location'], $attributes['dropoff_location'], now(), $passenger);

        $booking = Booking::create($attributes + [
            'calculated_fare' => $quote->total,
            'discount_type' => $quote->discountType,
            'discount_amount_applied' => $quote->discountAmount,
        ]);
        Payment::create(['booking_id' => $booking->id, 'passenger_id' => $passenger->id, 'amount' => $quote->total, 'payment_method' => $paymentMethod, 'status' => 'PENDING']);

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
        $expired = $offer->offered_at->lt(now()->subSeconds(DispatchOfferSent::OFFER_SECONDS + self::OFFER_GRACE_SECONDS));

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
            'offer_expires_in' => $offer ? max(0, DispatchOfferSent::OFFER_SECONDS - (int) $offer->offered_at->diffInSeconds(now(), true)) : null,
            'passengers_on_trip' => $booking->trip ? $this->seatedCount($booking->trip) : null,
        ];
    }

    /** Uniform random 4-digit PIN, "0000" to "9999". */
    public static function boardingPin(): string
    {
        return str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    public static function capacity(): int
    {
        return max(1, (int) (SystemConfiguration::where('key', 'STANDARD_PASSENGER_CAPACITY')->value('value') ?? 3));
    }

    private function seatedCount(Trip $trip): int
    {
        return Booking::where('trip_id', $trip->id)->whereIn('status', self::SEATED_STATUSES)->count();
    }

    /** Nearest active terminal (within MAX_DISPATCH_METERS) with at least one WAITING driver. */
    private function nearestTerminalWithDriver(Point $pickup): Terminal
    {
        $id = DB::table('terminals')
            ->selectRaw('terminals.id, ST_Distance_Sphere(terminals.location, ST_SRID(Point(?, ?), 4326)) AS meters', [$pickup->longitude, $pickup->latitude])
            ->where('terminals.is_active', true)->where('terminals.is_delete', 0)
            ->whereExists(fn ($q) => $q->from('terminal_queues')->whereColumn('terminal_queues.terminal_id', 'terminals.id')
                ->where('terminal_queues.status', 'WAITING')->where('terminal_queues.is_delete', 0))
            ->havingRaw('meters <= ?', [self::MAX_DISPATCH_METERS])
            ->orderBy('meters')->value('id');

        return Terminal::find($id)
            ?? throw new DispatchException(DispatchException::NO_DRIVER, 'No tricycles are available near you right now. Try again in a few minutes.');
    }

    /** WERIDE: the terminal the passenger is at. */
    private function terminalAt(Point $pickup): Terminal
    {
        $id = DB::table('terminals')
            ->selectRaw('id, ST_Distance_Sphere(location, ST_SRID(Point(?, ?), 4326)) AS meters', [$pickup->longitude, $pickup->latitude])
            ->where('is_active', true)->where('is_delete', 0)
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
            ->first(fn (Trip $t) => $this->seatedCount($t) < self::capacity());
    }

    /**
     * WERIDE_SHARED: an IN_PROGRESS shared trip with a free seat whose driver is near the
     * new pickup and whose route heads the same way (within 30 degrees).
     */
    private function matchingSharedTrip(Point $pickup, Point $dropoff): ?Trip
    {
        $heading = self::bearing($pickup, $dropoff);

        return Trip::with(['bookings' => fn ($q) => $q->oldest()])->where('trip_type', 'WERIDE_SHARED')->where('status', 'IN_PROGRESS')->get()
            ->filter(fn (Trip $t) => $this->seatedCount($t) < self::capacity())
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
