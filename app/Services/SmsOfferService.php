<?php

namespace App\Services;

use App\Events\DispatchOfferSent;
use App\Exceptions\DispatchException;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\SystemConfiguration;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Support\Text;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;

/**
 * Phase 40.4: ride offers by SMS when the driver app cannot reach the server.
 *
 * The rider app sends its location every few seconds while the driver is online. When a ride is
 * offered to a driver whose app has been silent for DISPATCH_SMS_OFFER_AFTER_SECONDS, the offer
 * is also texted, with a 4-digit code. The driver replies OO 1234 to take it or HINDI 1234 to pass,
 * through the same inbound number as booking by text (/api/v1/sms/inbound). An SMS takes longer
 * than a push, so such an offer stays open for SMS_OFFER_SECONDS instead of 20 seconds.
 */
class SmsOfferService
{
    public const SMS_OFFER_SECONDS = 90;

    public const DEFAULT_SILENT_SECONDS = 60;

    public const ACCEPT_WORDS = ['OO', 'YES', 'TANGGAP', 'G'];

    public const DECLINE_WORDS = ['HINDI', 'NO', 'PASA'];

    public function __construct(private readonly SmsService $sms, private readonly ActivityLoggerService $logger) {}

    /** Seconds the driver has to answer this offer. */
    public static function secondsToAnswer(DispatchLog $offer): int
    {
        return $offer->sms_sent_at ? self::SMS_OFFER_SECONDS : DispatchOfferSent::OFFER_SECONDS;
    }

    /** Seconds without a location from the driver's app before offers also go by SMS. 0 turns it off. */
    public static function silentAfter(): int
    {
        return (int) (SystemConfiguration::where('key', 'DISPATCH_SMS_OFFER_AFTER_SECONDS')->value('value') ?? self::DEFAULT_SILENT_SECONDS);
    }

    /**
     * True when the driver's app has been quiet for the set time: the newest of its queue
     * heartbeat and its last GPS fix (as the terminal geofence check counts it) is too old.
     */
    public function appIsSilent(string $driverId): bool
    {
        $after = self::silentAfter();
        if ($after <= 0) {
            return false;
        }
        $heartbeat = TerminalQueue::where('driver_id', $driverId)->whereIn('status', TerminalQueueService::LIVE_STATUSES)
            ->value('last_heartbeat_at');
        $fix = rescue(fn () => Redis::zscore(DriverLocationService::SEEN_KEY, $driverId), null, report: false);
        $lastSeen = max($heartbeat ? Carbon::parse($heartbeat)->timestamp : 0, is_numeric($fix) ? (int) $fix : 0);

        return $lastSeen < now()->subSeconds($after)->timestamp;
    }

    /** Texts the offer when the driver's app is silent. Returns true when the SMS went out. */
    public function sendIfAppSilent(DispatchLog $offer): bool
    {
        if (! $this->appIsSilent($offer->driver_id)) {
            return false;
        }
        /** @var User|null $driver */
        $driver = $offer->driver;
        /** @var Booking|null $booking */
        $booking = $offer->booking;
        if (! $driver?->phone_number || ! $booking) {
            return false;
        }

        $code = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $text = Text::for($driver, 'iPasada ride offer: pick up at {pickup}, to {dropoff}, fare {fare}. Reply OO {code} within {seconds} seconds to take it, or HINDI {code} to pass.', [
            'pickup' => mb_substr($booking->pickup_address ?: 'the terminal', 0, 60),
            'dropoff' => mb_substr($booking->dropoff_address ?: 'the drop-off', 0, 60),
            'fare' => '₱'.number_format((float) $booking->calculated_fare, 2),
            'code' => $code,
            'seconds' => self::SMS_OFFER_SECONDS,
        ]);
        if (! $this->sms->send($driver->phone_number, $text)) {
            return false;
        }

        $offer->update(['sms_code' => $code, 'sms_sent_at' => now()]);
        $this->logger->log('ride_offer_sent_by_sms', $offer, null, ['driver_id' => $driver->id]);

        return true;
    }

    /**
     * A driver's text back (OO 1234 / HINDI 1234). Null when the text is not about an offer, so it
     * goes on to booking by text.
     *
     * @param  list<string>  $words
     */
    public function reply(string $phone, array $words, DispatchService $dispatch): ?string
    {
        $keyword = strtoupper($words[0] ?? '');
        $accept = in_array($keyword, self::ACCEPT_WORDS, true);
        if (! $accept && ! in_array($keyword, self::DECLINE_WORDS, true)) {
            return null;
        }
        $driver = User::where('phone_number', $phone)->where('role', 'DRIVER')->first();
        if (! $driver) {
            return null;
        }

        $code = preg_replace('/\D/', '', $words[1] ?? '');
        $offer = DispatchLog::with('booking')->where('driver_id', $driver->id)->whereNotNull('sms_sent_at')
            ->where('sms_code', $code)->latest('offered_at')->first();
        if (! $offer) {
            return Text::for($driver, 'iPasada: We could not find a ride offer with that code.');
        }

        try {
            if ($accept) {
                $dispatch->acceptOffer($driver, $offer);
                /** @var Booking $booking */
                $booking = $offer->booking;

                return Text::for($driver, 'iPasada: The ride is yours. Pick up {name} at {pickup}. Open the app when you have signal.', [
                    // A walk-in or texted booking carries the rider's own name; the account is the TODA's.
                    'name' => $booking->contact_name ?: ($booking->passenger()->value('full_name') ?? ''),
                    'pickup' => mb_substr($booking->pickup_address ?: 'the terminal', 0, 60),
                ]);
            }
            $dispatch->declineOffer($driver, $offer);

            return Text::for($driver, 'iPasada: You passed on the ride.');
        } catch (DispatchException) {
            return Text::for($driver, 'iPasada: That ride offer has ended.');
        }
    }
}
