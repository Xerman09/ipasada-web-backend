<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Phase 38.2: a passenger's request for a pabili's item cost back.
 *
 * @property string $id
 * @property string $errand_id
 * @property string $booking_id
 * @property string $passenger_id
 * @property string $reason
 * @property string $note
 * @property string $amount
 * @property string $status
 * @property bool|null $charge_driver
 * @property string|null $decision_note
 * @property Carbon|null $decided_at
 * @property Carbon $created_at
 */
class ErrandRefund extends Model
{
    use HasUuids;

    public const REASONS = [
        'WRONG_ITEMS' => 'Wrong items',
        'MISSING_ITEMS' => 'Some items missing',
        'DAMAGED' => 'Items damaged',
        'NOT_DELIVERED' => 'Not delivered',
    ];

    public const STATUS_LABELS = [
        'PENDING' => 'Waiting for review',
        'APPROVED' => 'Approved, waiting for a second admin',
        'REFUNDED' => 'Refunded',
        'DECLINED' => 'Declined',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'charge_driver' => 'boolean',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Errand, $this> */
    public function errand(): BelongsTo
    {
        return $this->belongsTo(Errand::class);
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return BelongsTo<User, $this> */
    public function passenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passenger_id');
    }

    /** The passenger's view. */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'reason' => $this->reason,
            'reason_label' => self::REASONS[$this->reason] ?? $this->reason,
            'amount' => (float) $this->amount,
            'status' => $this->status,
            'status_label' => self::STATUS_LABELS[$this->status] ?? $this->status,
            'decision_note' => $this->status === 'DECLINED' ? $this->decision_note : null,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
