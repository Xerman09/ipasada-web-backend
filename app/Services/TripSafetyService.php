<?php

namespace App\Services;

use App\Events\RideCheckChanged;
use App\Events\TripMessageSent;
use App\Events\TripSafetyAlert;
use App\Models\Booking;
use App\Models\RideCheck;
use App\Models\Trip;
use App\Models\TripMessage;
use App\Models\User;
use App\Models\UserEmergencyContact;
use App\Support\SafeBroadcast;
use App\Support\Text;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Safer rides (Phase 19):
 * - auto-share: when a passenger who turned it on is picked up, their emergency contacts get a text
 *   with the live tracking link (once per ride);
 * - ride check: when the route watchdog sees a trip stop or leave its route, everyone on it is
 *   asked "Is everything OK?". "Help" raises an SOS; no answer from a passenger in 3 minutes goes
 *   to the command center;
 * - trip chat: short messages between a passenger and their driver while the ride is on.
 */
class TripSafetyService
{
    public const NO_ANSWER_SECONDS = 180;

    /** Chat stays open this long after drop-off, for "I left my umbrella". */
    public const CHAT_AFTER_DROPOFF_MINUTES = 30;

    public const CHAT_STATUSES = ['ACCEPTED', 'BOARDED'];

    public function __construct(
        private SmsService $sms,
        private PushNotificationService $push,
        private SosService $sos,
        private ActivityLoggerService $logger,
    ) {}

    // --- Auto-share ---------------------------------------------------------------------------

    /** @return int contacts texted (0 when off, already shared, or nobody to text) */
    public function shareTripStarted(Booking $booking): int
    {
        $passenger = $booking->passenger;
        if (! $passenger?->auto_share_trips || $booking->trip_shared_at) {
            return 0;
        }
        $claimed = Booking::whereKey($booking->id)->whereNull('trip_shared_at')->update(['trip_shared_at' => now()]);
        if (! $claimed) {
            return 0;
        }

        $url = rtrim((string) config('services.tracking.base_url'), '/').'/'.$booking->share_token;
        $plate = $booking->trip?->vehicle?->plate_number;
        // Contacts get the text in the passenger's language: they are usually family.
        $name = $passenger->first_name ?: Str::before((string) $passenger->full_name, ' ') ?: 'Your contact';
        $message = $plate
            ? Text::for($passenger, 'iPasada: {name} started a tricycle ride (plate {plate}). Follow it live: {url}', ['name' => $name, 'plate' => $plate, 'url' => $url])
            : Text::for($passenger, 'iPasada: {name} started a tricycle ride. Follow it live: {url}', ['name' => $name, 'url' => $url]);

        $contacts = UserEmergencyContact::where('user_id', $passenger->id)->get();
        $sent = $contacts->filter(fn (UserEmergencyContact $c) => $this->sms->send($c->contact_phone, $message))->count();
        $this->logger->log('trip_auto_shared', $booking, null, ['contacts' => $contacts->count(), 'sms_sent' => $sent]);

        return $sent;
    }

    // --- Ride check ---------------------------------------------------------------------------

    /** Ask everyone on the trip. One open check per trip at a time. */
    public function openRideCheck(Trip $trip, string $reason, ?Point $where = null): ?RideCheck
    {
        if (RideCheck::where('trip_id', $trip->id)->where('status', 'OPEN')->exists()) {
            return null;
        }
        $riders = Booking::where('trip_id', $trip->id)->where('status', 'BOARDED')->with('passenger')->get();
        if ($riders->isEmpty()) {
            return null;
        }

        $check = RideCheck::create([
            'trip_id' => $trip->id, 'reason' => $reason, 'status' => 'OPEN', 'answers' => [],
            'latitude' => $where?->latitude, 'longitude' => $where?->longitude, 'asked_at' => now(),
        ]);
        $this->logger->log('ride_check_opened', $check, null, ['reason' => $reason, 'passengers' => $riders->count()]);

        $ask = fn (?User $u) => [Text::for($u, 'Is everything OK?'),
            Text::for($u, '{reason} Tap OK if you are fine, or Help for the SOS team.', ['reason' => RideCheck::REASONS[$reason] ?? 'Just checking in.'])];
        foreach ($riders as $b) {
            rescue(fn () => $this->push->send($b->passenger, ...$ask($b->passenger), data: ['type' => 'RIDE_CHECK', 'ride_check_id' => $check->id, 'booking_id' => $b->id]), report: true);
        }
        rescue(fn () => $this->push->send($trip->driver, ...$ask($trip->driver), data: ['type' => 'RIDE_CHECK', 'ride_check_id' => $check->id]), report: true);
        $this->broadcast($check, $riders->pluck('passenger_id')->all(), $trip->driver_id);

        return $check;
    }

    /**
     * OK or HELP from someone on the trip. Help raises an SOS at once. The check closes as OK once
     * every passenger on board has said OK (the driver's answer is recorded but not required).
     */
    public function answer(RideCheck $check, User $user, string $answer, ?Point $where = null): RideCheck
    {
        $trip = $check->trip;
        $passengerIds = Booking::where('trip_id', $trip->id)->where('status', 'BOARDED')->pluck('passenger_id')->all();
        abort_unless($trip->driver_id === $user->id || in_array($user->id, $passengerIds, true), 403, 'You are not on this trip.');
        abort_unless(in_array($check->status, ['OPEN', 'NO_ANSWER'], true), 409, 'This check is already closed.');

        $check = DB::transaction(function () use ($check, $user, $answer, $passengerIds) {
            $locked = RideCheck::whereKey($check->id)->lockForUpdate()->first();
            $answers = $locked->answers ?? [];
            $answers[$user->id] = ['answer' => $answer, 'at' => now()->toIso8601String()];
            $status = $locked->status;
            if ($answer === 'HELP') {
                $status = 'HELP';
            } elseif ($status !== 'HELP' && collect($passengerIds)->every(fn ($id) => ($answers[$id]['answer'] ?? null) === 'OK')) {
                $status = 'OK';
            }
            $locked->update(['answers' => $answers, 'status' => $status, 'closed_at' => in_array($status, ['OK', 'HELP'], true) ? now() : null]);

            return $locked;
        });
        $this->logger->log('ride_check_answered', $check, null, ['answer' => $answer, 'by_role' => $user->role->value, 'status' => $check->status]);

        if ($answer === 'HELP') {
            $at = $where ?? ($check->latitude ? new Point((float) $check->latitude, (float) $check->longitude, 4326) : null);
            if ($at) {
                $this->sos->triggerSos($user, $trip->id, $at);
            }
        }
        $this->broadcast($check, $passengerIds, $trip->driver_id);

        return $check;
    }

    /** Checks no passenger answered in time go to the command center. Runs every minute. */
    public function expireRideChecks(): int
    {
        $late = RideCheck::with('trip')->where('status', 'OPEN')->where('asked_at', '<=', now()->subSeconds(self::NO_ANSWER_SECONDS))->get();
        foreach ($late as $check) {
            $check->update(['status' => 'NO_ANSWER']);
            $this->logger->log('ride_check_no_answer', $check, null, ['reason' => $check->reason]);
            SafeBroadcast::send(new TripSafetyAlert($check->trip, 'RIDE_CHECK_NO_ANSWER',
                'A passenger did not answer "Is everything OK?" within 3 minutes.', (float) $check->latitude, (float) $check->longitude));
        }

        return $late->count();
    }

    /** The open check this person should answer on this trip, if any. */
    public function openCheckFor(Trip $trip, User $user): ?RideCheck
    {
        $check = RideCheck::where('trip_id', $trip->id)->whereIn('status', ['OPEN', 'NO_ANSWER'])->latest('asked_at')->first();

        return $check && ! isset(($check->answers ?? [])[$user->id]) ? $check : null;
    }

    // --- Trip chat ----------------------------------------------------------------------------

    public function canChat(Booking $booking): bool
    {
        // Phase 21: a rider booked by a dispatcher or by text has no app to chat in.
        if (($booking->booking_channel ?? 'APP') !== 'APP') {
            return false;
        }

        return in_array($booking->status, self::CHAT_STATUSES, true)
            || ($booking->status === 'COMPLETED' && $booking->dropped_off_at?->gt(now()->subMinutes(self::CHAT_AFTER_DROPOFF_MINUTES)));
    }

    /** @return 'PASSENGER'|'DRIVER'|null */
    public function roleIn(Booking $booking, User $user): ?string
    {
        if ($booking->passenger_id === $user->id) {
            return 'PASSENGER';
        }

        return $booking->trip && $booking->trip->driver_id === $user->id ? 'DRIVER' : null;
    }

    public function sendMessage(Booking $booking, User $sender, string $body): TripMessage
    {
        $role = $this->roleIn($booking, $sender);
        abort_unless($role !== null, 404, 'Booking not found.');
        abort_unless($booking->trip_id, 409, 'Chat opens once a driver accepts your ride.');
        abort_unless($this->canChat($booking), 409, 'Chat for this ride has closed.');

        $message = TripMessage::create(['booking_id' => $booking->id, 'sender_id' => $sender->id, 'sender_role' => $role, 'body' => trim($body), 'created_at' => now()]);

        $to = $role === 'PASSENGER' ? $booking->trip->driver : $booking->passenger;
        if ($to) {
            $title = Text::for($to, $role === 'PASSENGER' ? 'Message from your passenger' : 'Message from your driver');
            rescue(fn () => $this->push->send($to, $title, Str::limit($message->body, 120), ['type' => 'TRIP_MESSAGE', 'booking_id' => $booking->id], saveToInbox: false), report: true);
        }
        TripMessageSent::safeDispatch([$booking->passenger_id], $booking->trip->driver_id, [
            'booking_id' => $booking->id, 'id' => $message->id, 'from' => $role, 'body' => $message->body, 'created_at' => $message->created_at->toIso8601String(),
        ]);

        return $message;
    }

    private function broadcast(RideCheck $check, array $passengerIds, ?string $driverId): void
    {
        RideCheckChanged::safeDispatch($passengerIds, $driverId, ['id' => $check->id, 'trip_id' => $check->trip_id, 'status' => $check->status, 'reason' => $check->reason]);
    }
}
