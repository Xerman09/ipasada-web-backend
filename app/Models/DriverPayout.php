<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Phase 45.8: one week's list of what drivers are owed for fares paid to iPasada. */
class DriverPayout extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['period_from' => 'date', 'period_to' => 'date', 'approved_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DriverPayoutLine::class, 'payout_id');
    }

    public function sends(): HasMany
    {
        return $this->hasMany(DriverPayoutSend::class, 'payout_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** "Dec 14 to 20, 2026" */
    public function period(): string
    {
        $sameMonth = $this->period_from->isSameMonth($this->period_to);

        return $this->period_from->format('M j').' to '.$this->period_to->format($sameMonth ? 'j, Y' : 'M j, Y');
    }
}
