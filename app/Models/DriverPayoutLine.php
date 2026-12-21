<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 45.8: what one driver is owed on one week's list. */
class DriverPayoutLine extends Model
{
    use HasUuids;

    public const LABELS = [
        'READY' => 'To be paid',
        'HELD' => 'On hold',
        'PAID' => 'Paid, waiting for the driver to confirm',
        'CONFIRMED' => 'Paid and confirmed',
        'DISPUTED' => 'Driver says not received',
        'CARRIED' => 'Moved to the next list',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fares' => 'decimal:2', 'carried' => 'decimal:2', 'amount' => 'decimal:2', 'paid_at' => 'datetime', 'confirmed_at' => 'datetime'];
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(DriverPayout::class, 'payout_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function toda(): BelongsTo
    {
        return $this->belongsTo(Toda::class, 'toda_id');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }
}
