<?php

namespace App\Services;

use App\Exceptions\DispatchException;
use App\Models\DriverTodaMembership;
use App\Models\RecurringRide;
use App\Models\ScheduledRide;
use App\Models\User;
use App\Support\Assistance;
use App\Support\Text;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Book ahead and regular rides (Phase 20).
 *
 * A passenger books a ride for later (30 minutes to 7 days ahead) or a repeat rule (weekdays at
 * 6:30 AM). Drivers of the pickup's TODA see upcoming rides and may accept one in advance. The
 * passenger gets a reminder 30 minutes before; 10 minutes before, the ride becomes a normal
 * booking (DispatchService::dispatchScheduled). If no driver is free by 10 minutes after the
 * pickup time, it is marked missed and the passenger is told.
 */
class ScheduledRideService
{
    public const MIN_LEAD_MINUTES = 30;

    public const MAX_DAYS_AHEAD = 7;

    public const MAX_UPCOMING = 10;

    public const REMINDER_MINUTES = 30;

    public const DISPATCH_MINUTES = 10;

    public const GIVE_UP_AFTER_MINUTES = 10;

    /** Repeat rules make this many days of rides ahead. */
    public const RECURRING_DAYS_AHEAD = 2;

    /** A driver cannot hold two booked rides closer than this. */
    public const DRIVER_GAP_MINUTES = 45;

    public function __construct(
        private DispatchService $dispatch,
        private FareCalculatorService $fares,
        private PushNotificationService $push,
        private ActivityLoggerService $logger,
    ) {}

    // --- Passenger ----------------------------------------------------------------------------

    public function book(User $passenger, array $data, Carbon $pickupAt, ?RecurringRide $rule = null): ScheduledRide
    {
        $this->assertCanSchedule($passenger);
        if ($pickupAt->lt(now()->addMinutes(self::MIN_LEAD_MINUTES)) || $pickupAt->gt(now()->addDays(self::MAX_DAYS_AHEAD))) {
            throw ValidationException::withMessages(['pickup_at' => 'Choose a time at least '.self::MIN_LEAD_MINUTES.' minutes from now and within '.self::MAX_DAYS_AHEAD.' days.']);
        }
        if (! $rule && ScheduledRide::where('passenger_id', $passenger->id)->where('status', 'SCHEDULED')->count() >= self::MAX_UPCOMING) {
            throw ValidationException::withMessages(['pickup_at' => 'You already have '.self::MAX_UPCOMING.' rides booked. Cancel one first.']);
        }
        $todaId = $rule?->toda_id ?? $this->todaAt((float) $data['pickup_latitude'], (float) $data['pickup_longitude']);

        $ride = ScheduledRide::create([
            'passenger_id' => $passenger->id, 'recurring_ride_id' => $rule?->id, 'toda_id' => $todaId,
            ...$this->tripFields($data), 'pickup_at' => $pickupAt, 'status' => 'SCHEDULED',
            'estimated_fare' => $this->estimate($todaId, $data, $pickupAt, $passenger),
        ]);
        $this->logger->log('scheduled_ride_booked', $ride, null, ['pickup_at' => $pickupAt->toIso8601String(), 'repeat' => (bool) $rule]);

        return $ride;
    }

    public function createRepeat(User $passenger, array $data): RecurringRide
    {
        $this->assertCanSchedule($passenger);
        if (RecurringRide::where('passenger_id', $passenger->id)->where('is_active', true)->count() >= 5) {
            throw ValidationException::withMessages(['days' => 'You can keep up to 5 repeat rides. Stop one first.']);
        }
        $rule = RecurringRide::create([
            'passenger_id' => $passenger->id,
            'toda_id' => $this->todaAt((float) $data['pickup_latitude'], (float) $data['pickup_longitude']),
            ...$this->tripFields($data),
            'days' => array_values(array_unique(array_map('intval', $data['days']))),
            'pickup_time' => substr($data['pickup_time'], 0, 5).':00',
            'ends_on' => $data['ends_on'] ?? null,
            'is_active' => true,
        ]);
        $this->logger->log('recurring_ride_created', $rule, null, ['days' => $rule->days, 'time' => $rule->pickup_time]);
        $this->generate($rule);

        return $rule;
    }

    /** Stop a repeat: no new rides, and its upcoming ones are cancelled. */
    public function stopRepeat(RecurringRide $rule): int
    {
        $rule->update(['is_active' => false]);
        $cancelled = 0;
        foreach ($rule->rides()->where('status', 'SCHEDULED')->get() as $ride) {
            $this->cancel($ride, 'The repeat ride was stopped.');
            $cancelled++;
        }
        $this->logger->log('recurring_ride_stopped', $rule, null, ['cancelled' => $cancelled]);

        return $cancelled;
    }

    public function cancel(ScheduledRide $ride, string $note = 'Cancelled by the passenger.'): void
    {
        abort_unless($ride->status === 'SCHEDULED', 409, $ride->status === 'DISPATCHED' ? 'This ride has started. Cancel it from the ride screen.' : 'This ride is no longer booked.');
        $driver = $ride->driver;
        $ride->update(['status' => 'CANCELLED', 'status_note' => $note]);
        $this->logger->log('scheduled_ride_cancelled', $ride, null, ['note' => $note]);
        if ($driver) {
            rescue(fn () => $this->push->send($driver, Text::for($driver, 'Booked ride cancelled'), Text::for($driver, 'The passenger cancelled the {when} ride you accepted.', ['when' => $this->when($ride, $driver)]), ['type' => 'SCHEDULED_RIDE', 'scheduled_ride_id' => $ride->id]), report: true);
        }
    }

    // --- Driver -------------------------------------------------------------------------------

    /** Upcoming rides a driver can see: open ones in their TODA in the next 2 days, and their own. */
    public function forDriver(User $driver)
    {
        $todaId = DriverTodaMembership::where('driver_id', $driver->id)->where('is_active', true)->value('toda_id');

        return ScheduledRide::with('passenger:id,first_name,full_name')->where('status', 'SCHEDULED')
            ->where('pickup_at', '>', now())
            ->where(fn ($q) => $q->where('driver_id', $driver->id)
                ->orWhere(fn ($q) => $q->whereNull('driver_id')->where('toda_id', $todaId)->where('pickup_at', '<=', now()->addDays(2))))
            ->orderBy('pickup_at')->get();
    }

    public function claim(ScheduledRide $ride, User $driver): ScheduledRide
    {
        $member = DriverTodaMembership::where('driver_id', $driver->id)->where('is_active', true)->where('toda_id', $ride->toda_id)->exists();
        abort_unless($member && $driver->driverProfile?->verification_status === 'APPROVED', 403, 'Only approved drivers of this TODA can accept this ride.');

        return DB::transaction(function () use ($ride, $driver) {
            $locked = ScheduledRide::whereKey($ride->id)->lockForUpdate()->first();
            abort_unless($locked->status === 'SCHEDULED' && ! $locked->driver_id, 409, 'Another driver already accepted this ride.');
            abort_unless($locked->pickup_at->gt(now()->addMinutes(self::DISPATCH_MINUTES + 5)), 409, 'It is too close to the pickup time to accept in advance.');
            $clash = ScheduledRide::where('driver_id', $driver->id)->where('status', 'SCHEDULED')
                ->whereBetween('pickup_at', [$locked->pickup_at->copy()->subMinutes(self::DRIVER_GAP_MINUTES), $locked->pickup_at->copy()->addMinutes(self::DRIVER_GAP_MINUTES)])->exists();
            abort_if($clash, 409, 'You already accepted a ride close to this time.');

            $locked->update(['driver_id' => $driver->id, 'claimed_at' => now()]);
            $this->logger->log('scheduled_ride_accepted', $locked, null, ['driver_id' => $driver->id]);
            $first = Str::before((string) $driver->full_name, ' ');
            $p = $locked->passenger;
            rescue(fn () => $this->push->send($p, Text::for($p, 'Your booked ride has a driver'), Text::for($p, '{name} will pick you up {when}.', ['name' => $first, 'when' => $this->when($locked, $p)]), ['type' => 'SCHEDULED_RIDE', 'scheduled_ride_id' => $locked->id]), report: true);

            return $locked;
        });
    }

    public function release(ScheduledRide $ride, User $driver): void
    {
        abort_unless($ride->driver_id === $driver->id && $ride->status === 'SCHEDULED', 409, 'You have not accepted this ride.');
        $ride->update(['driver_id' => null, 'claimed_at' => null]);
        $this->logger->log('scheduled_ride_released', $ride, null, ['driver_id' => $driver->id, 'minutes_before' => (int) now()->diffInMinutes($ride->pickup_at)]);
        $p = $ride->passenger;
        rescue(fn () => $this->push->send($p, Text::for($p, 'Finding another driver'), Text::for($p, 'The driver for your {when} ride can no longer make it. Your ride is still booked; another driver will be found.', ['when' => $this->when($ride, $p)]), ['type' => 'SCHEDULED_RIDE', 'scheduled_ride_id' => $ride->id]), report: true);
    }

    // --- Every minute -------------------------------------------------------------------------

    /** @return array{generated: int, reminded: int, dispatched: int, missed: int} */
    public function tick(): array
    {
        $generated = RecurringRide::where('is_active', true)->get()->sum(fn (RecurringRide $r) => $this->generate($r));

        $reminded = 0;
        ScheduledRide::with(['passenger', 'driver'])->where('status', 'SCHEDULED')->whereNull('reminded_at')
            ->where('pickup_at', '<=', now()->addMinutes(self::REMINDER_MINUTES))->where('pickup_at', '>', now())->get()
            ->each(function (ScheduledRide $ride) use (&$reminded) {
                $ride->update(['reminded_at' => now()]);
                $p = $ride->passenger;
                $time = $ride->pickup_at->format('g:i A');
                $body = $ride->driver
                    ? Text::for($p, '{name} will pick you up at {time}. Be at your pickup point.', ['name' => Str::before((string) $ride->driver->full_name, ' '), 'time' => $time])
                    : Text::for($p, 'We will find you a tricycle at {time}. Be at your pickup point.', ['time' => $time]);
                rescue(fn () => $this->push->send($p, Text::for($p, 'Your ride is soon'), $body, ['type' => 'SCHEDULED_RIDE', 'scheduled_ride_id' => $ride->id]), report: true);
                if ($ride->driver) {
                    $d = $ride->driver;
                    rescue(fn () => $this->push->send($d, Text::for($d, 'Booked ride soon'), Text::for($d, 'Pick-up at {time}.', ['time' => $time.($ride->pickup_address ? ' · '.$ride->pickup_address : '')]), ['type' => 'SCHEDULED_RIDE', 'scheduled_ride_id' => $ride->id]), report: true);
                }
                $reminded++;
            });

        $dispatched = 0;
        $missed = 0;
        ScheduledRide::with(['passenger', 'driver.driverProfile'])->where('status', 'SCHEDULED')
            ->where('pickup_at', '<=', now()->addMinutes(self::DISPATCH_MINUTES))->orderBy('pickup_at')->get()
            ->each(function (ScheduledRide $ride) use (&$dispatched, &$missed) {
                try {
                    $booking = $this->dispatch->dispatchScheduled($ride);
                    $ride->update(['status' => 'DISPATCHED', 'booking_id' => $booking->id]);
                    $this->logger->log('scheduled_ride_dispatched', $ride, null, ['booking_id' => $booking->id, 'to_accepted_driver' => $booking->status === 'ACCEPTED']);
                    $p = $ride->passenger;
                    $body = Text::for($p, $booking->status === 'ACCEPTED' ? 'Your driver is on the way. Open the app for the boarding PIN.' : 'Finding your tricycle now. Open the app for the boarding PIN.');
                    rescue(fn () => $this->push->send($p, Text::for($p, 'Your booked ride has started'), $body, ['type' => 'SCHEDULED_RIDE', 'booking_id' => $booking->id]), report: true);
                    $dispatched++;
                } catch (DispatchException $e) {
                    $gaveUp = $e->reason === DispatchException::ACTIVE_BOOKING || $ride->pickup_at->lt(now()->subMinutes(self::GIVE_UP_AFTER_MINUTES));
                    if ($gaveUp) {
                        $ride->update(['status' => 'MISSED', 'status_note' => $e->getMessage()]);
                        $this->logger->log('scheduled_ride_missed', $ride, null, ['reason' => $e->reason]);
                        rescue(fn () => $this->push->send($ride->passenger, Text::for($ride->passenger, 'Sorry, no tricycle for your booked ride'),
                            Text::for($ride->passenger, 'No driver was free for your {time} ride. Please book a ride now from the app.', ['time' => $ride->pickup_at->format('g:i A')]), ['type' => 'SCHEDULED_RIDE', 'scheduled_ride_id' => $ride->id]), report: true);
                        $missed++;
                    }
                }
            });

        return compact('generated', 'reminded', 'dispatched', 'missed');
    }

    /** Make the next days' rides for a repeat rule. Returns how many were made. */
    public function generate(RecurringRide $rule): int
    {
        if (! $rule->is_active) {
            return 0;
        }
        $made = 0;
        for ($d = 0; $d <= self::RECURRING_DAYS_AHEAD; $d++) {
            $day = today()->addDays($d);
            if (! in_array($day->dayOfWeekIso, array_map('intval', $rule->days), true) || ($rule->ends_on && $day->gt($rule->ends_on))) {
                continue;
            }
            $at = Carbon::parse($day->toDateString().' '.$rule->pickup_time, config('app.timezone'));
            if ($at->lt(now()->addMinutes(self::MIN_LEAD_MINUTES)) || ScheduledRide::where('recurring_ride_id', $rule->id)->where('pickup_at', $at)->exists()) {
                continue;
            }
            try {
                $this->book($rule->passenger, $rule->only(['pickup_latitude', 'pickup_longitude', 'pickup_address', 'dropoff_latitude', 'dropoff_longitude', 'dropoff_address', 'pickup_note', 'has_baggage', 'assistance']), $at, $rule);
                $made++;
            } catch (ValidationException) {
                // For example the passenger is no longer verified; try again next time.
            }
        }

        return $made;
    }

    // --- Helpers ------------------------------------------------------------------------------

    private function assertCanSchedule(User $passenger): void
    {
        if ($passenger->passengerProfile?->kyc_tier !== 'TIER_2_VERIFIED') {
            throw ValidationException::withMessages(['pickup_at' => 'Verify your identity first (Account → My information). Booking ahead is for verified passengers.']);
        }
        if ($passenger->passengerProfile?->is_suspended) {
            throw ValidationException::withMessages(['pickup_at' => 'Your account cannot book rides right now.']);
        }
    }

    private function todaAt(float $lat, float $lng): string
    {
        return DB::selectOne(
            "SELECT id FROM todas WHERE is_delete = 0 AND ST_Contains(boundary_polygon, ST_GeomFromText(?, 4326, 'axis-order=long-lat')) LIMIT 1",
            [sprintf('POINT(%F %F)', $lng, $lat)],
        )?->id ?? throw ValidationException::withMessages(['pickup_latitude' => 'That pickup point is outside every TODA area served by iPasada.']);
    }

    private function tripFields(array $data): array
    {
        return [
            'pickup_latitude' => $data['pickup_latitude'], 'pickup_longitude' => $data['pickup_longitude'], 'pickup_address' => $data['pickup_address'] ?? null,
            'dropoff_latitude' => $data['dropoff_latitude'], 'dropoff_longitude' => $data['dropoff_longitude'], 'dropoff_address' => $data['dropoff_address'] ?? null,
            'pickup_note' => filled($data['pickup_note'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $data['pickup_note'])) : null,
            'has_baggage' => (bool) ($data['has_baggage'] ?? false) || in_array('BAGGAGE', $data['assistance'] ?? [], true),
            'assistance' => Assistance::normalize($data['assistance'] ?? null),
        ];
    }

    private function estimate(string $todaId, array $data, Carbon $at, User $passenger): ?float
    {
        return rescue(fn () => $this->fares->calculateFare($todaId, 'IRIDE',
            new Point((float) $data['pickup_latitude'], (float) $data['pickup_longitude'], 4326),
            new Point((float) $data['dropoff_latitude'], (float) $data['dropoff_longitude'], 4326), $at, $passenger)->total, null, report: false);
    }

    /** "today at 3:00 PM", in the reader's language. */
    private function when(ScheduledRide $ride, ?User $reader = null): string
    {
        $day = $ride->pickup_at->isToday() ? 'today' : ($ride->pickup_at->isTomorrow() ? 'tomorrow' : $ride->pickup_at->format('D, M j'));

        return Text::for($reader, '{day} at {time}', ['day' => $day, 'time' => $ride->pickup_at->format('g:i A')]);
    }
}
