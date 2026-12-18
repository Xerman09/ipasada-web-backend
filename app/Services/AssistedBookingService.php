<?php

namespace App\Services;

use App\Exceptions\DispatchException;
use App\Models\Booking;
use App\Models\DestinationQrCode;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\Town;
use App\Models\User;
use App\Support\Assistance;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Phase 21, booking without a smartphone. Three ways in:
 *  - WALK_IN: a TODA dispatcher books a ride in the portal for someone standing at the terminal;
 *  - HOTLINE: the dispatcher logs a phoned-in booking, with the pickup pinned on the map;
 *  - SMS: the rider texts "SAKAY <terminal code> <where to>" to the iPasada number.
 *
 * These rides are booked on the TODA's walk-in account (one per TODA, never signed in to), paid
 * in cash, and offered to a terminal line like any iRide. The rider's name and phone number are
 * kept on the booking so the driver sees who to look for and the rider gets texts: the driver
 * and boarding PIN when someone accepts, or a note when no one does. Those contact details are
 * cleared after RETENTION_BOOKING_CONTACT_DAYS.
 */
class AssistedBookingService
{
    public const DISPATCHER_CHANNELS = ['WALK_IN', 'HOTLINE'];

    public const LABELS = ['APP' => 'App', 'WALK_IN' => 'Walk-in', 'HOTLINE' => 'Hotline', 'SMS' => 'Text'];

    /** First word of a text that books a ride, and one that cancels it. */
    public const SMS_BOOK_WORDS = ['SAKAY', 'RIDE', 'BOOK'];

    public const SMS_CANCEL_WORDS = ['CANCEL', 'KANSELA', 'HINTO'];

    /** Texts handled per phone number per hour; more are ignored (no reply, so no SMS loop). */
    public const SMS_PER_HOUR = 6;

    public function __construct(
        private readonly DispatchService $dispatch,
        private readonly SmsService $sms,
        private readonly ActivityLoggerService $logger,
        private readonly SmsOfferService $offers,
    ) {}

    /** 09171234567, 639171234567 or +639171234567 => +639171234567; anything else => null. */
    public static function normalisePhone(?string $phone): ?string
    {
        $d = preg_replace('/\D/', '', (string) $phone);

        return match (true) {
            strlen($d) === 11 && str_starts_with($d, '09') => '+63'.substr($d, 1),
            strlen($d) === 12 && str_starts_with($d, '639') => '+'.$d,
            strlen($d) === 10 && str_starts_with($d, '9') => '+63'.$d,
            default => null,
        };
    }

    /** The TODA's walk-in account: the passenger on every ride booked for someone without the app. */
    public function walkInAccount(Toda $toda): User
    {
        return User::firstOrCreate(
            ['phone_number' => 'WALKIN-'.strtoupper(substr(str_replace('-', '', $toda->id), 0, 13))],
            ['full_name' => "Walk-in riders · {$toda->code}", 'password' => Hash::make(Str::random(40)), 'role' => 'PASSENGER', 'is_active' => true],
        );
    }

    /**
     * A dispatcher books a ride for a walk-in or a caller. A walk-in leaves from the chosen
     * terminal; a phoned-in ride is picked up where the dispatcher pinned it, by the chosen
     * terminal or, when none is chosen, the TODA's nearest terminal with a waiting driver.
     *
     * @param  array{channel: string, terminal_id?: ?string, pickup_latitude?: ?float, pickup_longitude?: ?float, pickup_address?: ?string,
     *     dropoff_latitude: float, dropoff_longitude: float, dropoff_address?: ?string, contact_name: string, contact_phone?: ?string,
     *     has_baggage?: bool, pickup_note?: ?string}  $data
     *
     * @throws DispatchException NO_DRIVER
     */
    public function bookForRider(User $dispatcher, array $data): Booking
    {
        $toda = Toda::findOrFail($dispatcher->toda_id);
        $terminal = filled($data['terminal_id'] ?? null) ? Terminal::where('toda_id', $toda->id)->findOrFail($data['terminal_id']) : null;

        if ($data['channel'] === 'WALK_IN') {
            $pickup = new Point($terminal->location->latitude, $terminal->location->longitude, 4326);
            $pickupAddress = $terminal->name;
        } else {
            $pickup = new Point((float) $data['pickup_latitude'], (float) $data['pickup_longitude'], 4326);
            $pickupAddress = $data['pickup_address'] ?? null;
            // TODA areas: a TODA books pickups inside its own area only.
            if (! app(TodaAreaService::class)->contains($toda, $pickup)) {
                throw ValidationException::withMessages(['pickup_latitude' => "That pickup is outside the area of {$toda->name}. Your TODA can only pick up inside its own area."]);
            }
            $terminal ??= $this->dispatch->nearestTodaTerminalWithDriver($toda->id, $pickup);
        }

        $booking = $this->dispatch->dispatchAssisted($this->walkInAccount($toda), [
            'booking_channel' => $data['channel'],
            'booked_by' => $dispatcher->id,
            'contact_name' => trim($data['contact_name']),
            'contact_phone' => self::normalisePhone($data['contact_phone'] ?? null),
            'pickup_location' => $pickup,
            'dropoff_location' => new Point((float) $data['dropoff_latitude'], (float) $data['dropoff_longitude'], 4326),
            'pickup_address' => $pickupAddress,
            'dropoff_address' => $data['dropoff_address'] ?? null,
            'has_baggage' => (bool) ($data['has_baggage'] ?? false) || in_array('BAGGAGE', $data['assistance'] ?? [], true),
            'assistance' => Assistance::normalize($data['assistance'] ?? null),
            'pickup_note' => filled($data['pickup_note'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $data['pickup_note'])) : null,
        ], $terminal);

        $this->logger->log('assisted_booking_created', $booking, null, ['channel' => $data['channel'], 'terminal_id' => $terminal->id]);

        return $booking;
    }

    /** The dispatcher cancels a ride no driver has accepted yet. */
    public function cancel(User $dispatcher, Booking $booking): void
    {
        $this->dispatch->cancelByPassenger($booking);
        $this->logger->log('assisted_booking_cancelled', $booking, null, ['by' => $dispatcher->id]);
    }

    /** Called when a booking with a contact phone is accepted or cancelled. */
    public function textUpdate(Booking $booking, string $state): void
    {
        if ($state === 'ACCEPTED') {
            $booking->loadMissing('trip.driver:id,full_name', 'trip.vehicle:id,plate_number');
            $driver = strtok((string) $booking->trip?->driver?->full_name, ' ') ?: 'Your driver';
            $plate = $booking->trip?->vehicle?->plate_number;
            $this->sms->send($booking->contact_phone, "iPasada: {$driver}".($plate ? " (plate {$plate})" : '').' is coming for your tricycle ride. '
                ."Tell the driver your boarding PIN: {$booking->boarding_pin}. "
                .($booking->fare_at_dropoff ? 'Fare by distance, from ₱'.number_format((float) $booking->calculated_fare, 0).', cash; we text it when you get off.' : 'Fare ₱'.number_format((float) $booking->calculated_fare, 0).', cash.'));
        } elseif ($state === 'CANCELLED') {
            $again = $booking->booking_channel === 'SMS' ? ' Text SAKAY and the terminal code to try again.' : '';
            $town = $booking->toda_id ? Toda::whereKey($booking->toda_id)->value('lgu_municipality') : null;
            $this->sms->send($booking->contact_phone, 'iPasada: Your tricycle booking was cancelled. No tricycle was found or it was called off.'.$again.self::hotline($town));
        }
    }

    /**
     * Handles a text to the iPasada number and returns the reply (also sent back by SMS), or null
     * when the text is ignored (not a Philippine mobile number, or too many texts this hour).
     */
    public function handleText(string $from, string $text): ?string
    {
        $phone = self::normalisePhone($from);
        if (! $phone || RateLimiter::tooManyAttempts('sms-inbound:'.$phone, self::SMS_PER_HOUR)) {
            return null;
        }
        RateLimiter::hit('sms-inbound:'.$phone, 3600);

        $reply = $this->replyTo($phone, preg_split('/\s+/u', trim($text)) ?: []);
        $this->sms->send($phone, $reply);

        return $reply;
    }

    /** @param  list<string>  $words */
    private function replyTo(string $phone, array $words): string
    {
        // Phase 40.4: a driver answering a ride offer sent by SMS (OO 1234 / HINDI 1234).
        $offerReply = $this->offers->reply($phone, $words, $this->dispatch);
        if ($offerReply !== null) {
            return $offerReply;
        }

        $usage = 'iPasada: To book a tricycle, text SAKAY, the terminal code and where you are going, for example: SAKAY BAY1 City Hall. Text CANCEL to cancel.';
        $keyword = strtoupper($words[0] ?? '');
        $active = Booking::where('booking_channel', 'SMS')->where('contact_phone', $phone)->whereIn('status', DispatchService::ACTIVE_BOOKING_STATUSES)->latest()->first();

        if (in_array($keyword, self::SMS_CANCEL_WORDS, true)) {
            if (! $active) {
                return 'iPasada: You have no tricycle booking to cancel.';
            }
            try {
                $this->dispatch->cancelByPassenger($active);
            } catch (DispatchException) {
                return 'iPasada: A driver already took your ride. Tell the driver if you no longer need it.';
            }
            $this->logger->log('assisted_booking_cancelled', $active, null, ['by' => 'sms']);

            return 'iPasada: Your tricycle booking is cancelled.';
        }

        if (! in_array($keyword, self::SMS_BOOK_WORDS, true)) {
            return $usage;
        }

        $terminal = Terminal::with('toda:id,code,lgu_municipality')->where('sms_code', strtoupper($words[1] ?? ''))->where('is_active', true)->first();
        if (! $terminal) {
            return 'iPasada: We do not know that terminal code. Ask your TODA for the code posted at the terminal. '.$usage;
        }
        $town = $terminal->toda?->lgu_municipality;
        if ($active) {
            return 'iPasada: You already have a tricycle booking. Text CANCEL first to book a new one.';
        }

        // A known landmark of the TODA gives a real drop-off and fare; otherwise the driver is told the place.
        $place = mb_substr(trim(implode(' ', array_slice($words, 2))), 0, 100);
        $landmark = mb_strlen($place) >= 3
            ? DestinationQrCode::where('toda_id', $terminal->toda_id)->where('qr_type', 'DESTINATION_LANDMARK')->where('landmark_name', 'like', '%'.addcslashes($place, '%_\\').'%')->first()
            : null;
        $at = new Point($terminal->location->latitude, $terminal->location->longitude, 4326);

        try {
            $booking = $this->dispatch->dispatchAssisted($this->walkInAccount($terminal->toda), [
                'booking_channel' => 'SMS',
                'contact_phone' => $phone,
                'pickup_location' => $at,
                'dropoff_location' => $landmark ? new Point($landmark->destination_location->latitude, $landmark->destination_location->longitude, 4326) : $at,
                'pickup_address' => $terminal->name,
                'dropoff_address' => $landmark?->landmark_name ?? ($place !== '' ? $place : null),
                'pickup_note' => $landmark || $place === '' ? 'Booked by text.' : "Booked by text. Going to: {$place}",
                // Phase 39.4: with no known place, the driver sets the fare at drop-off.
                'fare_at_dropoff' => ! $landmark,
            ], $terminal);
        } catch (DispatchException $e) {
            // Phase 35.4: the town's hotline goes with every reply once the terminal (so the town) is known.
            return ($e->reason === DispatchException::TOWN_NOT_OPEN
                ? 'iPasada: '.$e->getMessage()
                : "iPasada: No tricycle is waiting at {$terminal->name} right now. Please try again in a few minutes.").self::hotline($town);
        }
        $this->logger->log('assisted_booking_created', $booking, null, ['channel' => 'SMS', 'terminal_id' => $terminal->id]);

        $fare = '₱'.number_format((float) $booking->calculated_fare, 0);

        return "iPasada: Finding you a tricycle at {$terminal->name}".($landmark ? " to {$landmark->landmark_name}, fare {$fare}" : ", fare from {$fare} by distance, set when you get off")
            .'. We will text you the driver and your PIN. Text CANCEL to cancel.'.self::hotline($town);
    }

    /** Phase 35.4: " Questions? Call the {town} hotline: 0917…" when the town has one, else nothing. */
    public static function hotline(?string $town): string
    {
        $phone = $town ? Town::where('name', $town)->value('hotline_phone') : null;

        return $phone ? " Questions? Call the {$town} hotline: {$phone}." : '';
    }
}
