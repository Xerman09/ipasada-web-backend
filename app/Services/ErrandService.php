<?php

namespace App\Services;

use App\Exceptions\DispatchException;
use App\Models\Booking;
use App\Models\Errand;
use App\Models\SystemConfiguration;
use App\Models\Town;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Phase 24: pabili and padala. An errand is a solo (iRide) booking that goes through the same
 * terminal queue, dispatch, commission and wallet as a ride. The passenger pays the ride fare
 * plus an errand fee; for pabili they also pay back what the items cost, in cash, at delivery.
 */
class ErrandService
{
    public const SETTINGS = [
        'ERRAND_FEE_PABILI' => 25,
        'ERRAND_FEE_PADALA' => 15,
        'ERRAND_MAX_BUDGET' => 1000,
    ];

    /** A setting, or the town's own value when it has one (Phase 28). */
    public static function setting(string $key, ?string $town = null): int
    {
        $v = Town::setting($town, $key) ?? SystemConfiguration::where('key', $key)->value('value');

        return is_numeric($v) ? max(0, (int) $v) : self::SETTINGS[$key];
    }

    /**
     * Phase 38.3: the most a passenger can set as a pabili budget with this TODA: the TODA's own
     * limit when it set one, never above the system's ERRAND_MAX_BUDGET.
     */
    public static function maxBudget(?string $todaId): int
    {
        $system = self::setting('ERRAND_MAX_BUDGET');
        $own = $todaId ? DB::table('todas')->where('id', $todaId)->value('pabili_max_budget') : null;

        return is_numeric($own) ? min((int) $own, $system) : $system;
    }

    /** @throws DispatchException when the budget is over the TODA's limit */
    public function assertWithinTodaLimit(array $errand, string $todaId): void
    {
        if ($errand['kind'] !== 'PABILI') {
            return;
        }
        $max = self::maxBudget($todaId);
        if ((float) $errand['budget'] > $max) {
            throw new DispatchException(DispatchException::ERRAND_INVALID, "This TODA takes pabili up to ₱{$max}. Lower your item budget.", 422);
        }
    }

    public function fee(string $kind, ?string $town = null): float
    {
        return (float) self::setting($kind === 'PABILI' ? 'ERRAND_FEE_PABILI' : 'ERRAND_FEE_PADALA', $town);
    }

    /**
     * Checks an errand request before anything is dispatched, and returns the cleaned errand.
     *
     * @param  array{kind: string, items: string, budget?: ?float, recipient_name?: ?string, recipient_phone?: ?string}  $errand
     */
    public function prepare(array $errand, string $paymentMethod): array
    {
        $kind = $errand['kind'];
        $clean = fn ($v) => filled($v) ? trim(preg_replace('/\s+/u', ' ', (string) $v)) : null;

        if ($kind === 'PABILI') {
            // The driver pays the store with their own money, so they are paid back in cash.
            if ($paymentMethod !== 'CASH') {
                throw new DispatchException(DispatchException::ERRAND_INVALID, 'Pabili is paid in cash, so the driver gets back what they paid for your items.', 422);
            }
            $max = self::setting('ERRAND_MAX_BUDGET');
            $budget = (float) ($errand['budget'] ?? 0);
            if ($budget <= 0 || $budget > $max) {
                throw new DispatchException(DispatchException::ERRAND_INVALID, "Set an item budget from ₱1 to ₱{$max}.", 422);
            }
        } elseif (! filled($errand['recipient_name'] ?? null) || ! filled($errand['recipient_phone'] ?? null)) {
            throw new DispatchException(DispatchException::ERRAND_INVALID, 'Add the name and number of the person who will receive the parcel.', 422);
        }

        return [
            'kind' => $kind,
            'items' => $clean($errand['items']),
            'budget' => $kind === 'PABILI' ? round((float) $errand['budget'], 2) : null,
            'errand_fee' => $this->fee($kind),
            'recipient_name' => $kind === 'PADALA' ? $clean($errand['recipient_name']) : null,
            'recipient_phone' => $kind === 'PADALA' ? $clean($errand['recipient_phone']) : null,
        ];
    }

    public function __construct(private readonly SmsService $sms) {}

    /**
     * Saves the errand with its booking (inside the booking's transaction). Phase 38.1: a padala
     * gets a delivery code the receiver gives the driver at the drop-off.
     */
    public function attach(Booking $booking, array $errand): Errand
    {
        $code = $errand['kind'] === 'PADALA' ? str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT) : null;

        return Errand::create($errand + ['booking_id' => $booking->id, 'delivery_code' => $code]);
    }

    /**
     * Phase 38.1: texts the receiver their code once the parcel is on its way (not at booking, so
     * a cancelled padala never texts them). The receiver has no account, so the text is in both
     * English and Filipino. The sender also sees the code in their app in case the text is late.
     */
    public function textDeliveryCode(Booking $booking, Errand $errand): void
    {
        if ($errand->kind !== 'PADALA' || ! $errand->delivery_code || $errand->delivery_code_sent_at || ! $errand->recipient_phone) {
            return;
        }
        $sender = strtok((string) $booking->passenger?->full_name, ' ') ?: 'Someone';
        $this->sms->send($errand->recipient_phone, "iPasada: {$sender} sent you a parcel by tricycle. Give the driver code {$errand->delivery_code} when you receive it. "
            ."/ May padala si {$sender} para sa iyo. Ibigay ang code {$errand->delivery_code} sa driver pagdating nito.");
        $errand->update(['delivery_code_sent_at' => now()]);
    }

    /** Phase 38.1: whether a padala needs a code at the drop-off (none for older bookings). */
    public function needsCode(Errand $errand): bool
    {
        return $errand->kind === 'PADALA' && $errand->delivery_code !== null;
    }

    /**
     * The driver has the parcel, or has bought the items: a photo (of the parcel, or of the items
     * with the receipt) and, for pabili, what the items cost. The errand is then on its way.
     */
    public function pickUp(Booking $booking, UploadedFile $photo, ?float $itemCost, ?Carbon $at = null): Errand
    {
        $at ??= now();
        $errand = $booking->errand;
        if ($errand->kind === 'PABILI') {
            if ($itemCost === null) {
                abort(422, 'Enter what the items cost, from the receipt.');
            }
            if ($itemCost > (float) $errand->budget) {
                abort(422, 'That is more than the passenger’s budget of ₱'.number_format((float) $errand->budget, 2).'. Message the passenger before buying.');
            }
        }

        $path = $this->storePhoto($errand, 'pickup', $photo);
        DB::transaction(function () use ($booking, $errand, $path, $itemCost, $at) {
            $errand->update([
                'pickup_photo_path' => $path,
                'picked_up_at' => $at,
                'item_cost' => $errand->kind === 'PABILI' ? round((float) $itemCost, 2) : null,
            ]);
            $booking->update(['status' => 'BOARDED', 'boarded_at' => $at]);
            $trip = $booking->trip;
            if ($trip->status !== 'IN_PROGRESS') {
                $trip->update(['status' => 'IN_PROGRESS', 'started_at' => $trip->started_at ?? $at]);
            }
        });

        return $errand->fresh();
    }

    /** The photo at the drop-off: the parcel or items with the receiver. */
    public function deliver(Booking $booking, UploadedFile $photo, ?Carbon $at = null): Errand
    {
        $errand = $booking->errand;
        $errand->update(['delivery_photo_path' => $this->storePhoto($errand, 'delivery', $photo), 'delivered_at' => $at ?? now()]);

        return $errand;
    }

    private function storePhoto(Errand $errand, string $which, UploadedFile $photo): string
    {
        $key = "errands/{$errand->id}/{$which}-".Str::lower(Str::random(16)).'.'.($photo->guessExtension() ?: 'jpg');
        Storage::disk('private_vault')->putFileAs(dirname($key), $photo, basename($key), ['visibility' => 'private']);

        return $key;
    }
}
