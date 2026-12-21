<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

/**
 * Phase 24: a pabili or padala riding on a solo booking. Photo paths are private_vault keys,
 * shown only through short-lived links.
 */
class Errand extends Model
{
    use HasUuids;

    public const KINDS = ['PABILI', 'PADALA'];

    protected $guarded = ['id'];

    /** Phase 38.1: only the sender (in their app) and the receiver (by SMS) see the code. */
    protected $hidden = ['delivery_code'];

    protected function casts(): array
    {
        return [
            'budget' => 'decimal:2',
            'errand_fee' => 'decimal:2',
            'item_cost' => 'decimal:2',
            'picked_up_at' => 'datetime',
            'delivered_at' => 'datetime',
            'delivery_code_sent_at' => 'datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return HasOne<ErrandRefund, $this> Phase 38.2 */
    public function refund(): HasOne
    {
        return $this->hasOne(ErrandRefund::class);
    }

    public function photoUrl(string $which): ?string
    {
        $path = $which === 'pickup' ? $this->pickup_photo_path : $this->delivery_photo_path;

        return $path ? rescue(fn () => Storage::disk('private_vault')->temporaryUrl($path, now()->addMinutes(30)), null, report: false) : null;
    }

    /** The cash the passenger hands the driver at delivery: the fare not paid in the app plus, for pabili, the items. */
    public function amountDue(Booking $booking): float
    {
        return round(max(0, (float) $booking->calculated_fare - $booking->paidInApp()) + (float) ($this->item_cost ?? 0), 2);
    }

    /** @param  bool  $anonymised  a driver's view 24 hours after the trip: no recipient, no photos */
    public function toApi(Booking $booking, bool $anonymised = false): array
    {
        if ($anonymised) {
            return ['id' => $this->id, 'kind' => $this->kind, 'errand_fee' => (float) $this->errand_fee, 'item_cost' => $this->item_cost !== null ? (float) $this->item_cost : null, 'anonymised' => true];
        }

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'items' => $this->items,
            'budget' => $this->budget !== null ? (float) $this->budget : null,
            'errand_fee' => (float) $this->errand_fee,
            'recipient_name' => $this->recipient_name,
            'recipient_phone' => $this->recipient_phone,
            // Phase 38.1: the rider app asks for the receiver's code at drop-off (never the code itself).
            'needs_delivery_code' => $this->kind === 'PADALA' && $this->delivery_code !== null,
            'item_cost' => $this->item_cost !== null ? (float) $this->item_cost : null,
            'amount_due' => $this->amountDue($booking),
            'picked_up_at' => $this->picked_up_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'pickup_photo_url' => $this->photoUrl('pickup'),
            'delivery_photo_url' => $this->photoUrl('delivery'),
        ];
    }
}
