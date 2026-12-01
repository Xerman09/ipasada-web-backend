<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A warning or suspension on a driver's discipline record. */
class DriverConductAction extends Model
{
    use HasCustomSoftDeletes, HasUuids;

    public const CATEGORIES = [
        'SAFETY' => 'Safety',
        'RUDENESS' => 'Rude or unprofessional',
        'OVERCHARGING' => 'Overcharging',
        'ROUTE' => 'Wrong or long route',
        'NO_SHOW' => 'Missed or abandoned pickup',
        'OTHER' => 'Other',
    ];

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'suspended_until' => 'datetime',
            'lifted_at' => 'datetime',
            'acknowledged_at' => 'datetime',
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function lifter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lifted_by');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id');
    }

    /** A suspension still in force: not lifted and not past its end. */
    public function isActiveSuspension(): bool
    {
        return $this->action === 'SUSPENSION' && ! $this->lifted_at && (! $this->suspended_until || $this->suspended_until->isFuture());
    }

    /** As the rider app shows it (no staff names). */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            'category' => $this->category,
            'reason' => $this->reason,
            'suspended_until' => $this->suspended_until?->toIso8601String(),
            'active' => $this->isActiveSuspension(),
            'lifted_at' => $this->lifted_at?->toIso8601String(),
            'acknowledged_at' => $this->acknowledged_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
