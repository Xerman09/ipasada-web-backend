<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Phase 26: repeated complaints about one driver, waiting for the TODA or an admin to look. It
 * changes nothing by itself; it closes when someone gives a warning or suspension, or decides
 * no action is needed.
 *
 * Phase 37.6: the driver is told when it opens and can give their side while it is open.
 *
 * @property Carbon|null $closed_at
 * @property Carbon|null $driver_notified_at
 * @property Carbon|null $driver_responded_at
 */
class ConductReview extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'ticket_ids' => 'array',
            'closed_at' => 'datetime',
            'driver_notified_at' => 'datetime',
            'driver_responded_at' => 'datetime',
        ];
    }

    /** As the rider app shows it: no passenger names and no staff names. */
    public function toDriverApi(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'reason' => $this->reason,
            'opened_at' => $this->created_at?->toIso8601String(),
            'response' => $this->driver_response,
            'responded_at' => $this->driver_responded_at?->toIso8601String(),
            'can_respond' => $this->status === 'OPEN',
            'outcome' => $this->status === 'CLOSED' ? $this->outcome : null,
            'closed_at' => $this->closed_at?->toIso8601String(),
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    /** @return BelongsTo<Toda, $this> */
    public function toda(): BelongsTo
    {
        return $this->belongsTo(Toda::class, 'toda_id');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
