<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A code iPasada gives out; each passenger can claim it once into a voucher (Phase 23). */
class PromoCode extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount_off' => 'decimal:2', 'max_off' => 'decimal:2', 'min_fare' => 'decimal:2',
            'percent_off' => 'integer', 'max_uses' => 'integer', 'uses_count' => 'integer', 'valid_days' => 'integer',
            'new_riders_only' => 'boolean', 'is_active' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime',
        ];
    }

    public function toda(): BelongsTo
    {
        return $this->belongsTo(Toda::class, 'toda_id');
    }

    public function vouchersUsed(): HasMany
    {
        return $this->hasMany(PassengerVoucher::class, 'promo_code_id')->where('status', 'USED');
    }

    public function isClaimable(): bool
    {
        return $this->is_active && $this->starts_at->lte(now()) && (! $this->ends_at || $this->ends_at->gt(now()))
            && ($this->max_uses === null || $this->uses_count < $this->max_uses);
    }

    /** "₱20 off" or "15% off, up to ₱30", plus a minimum fare. */
    public function describeOff(): string
    {
        return PassengerVoucher::offText($this->amount_off, $this->percent_off, $this->max_off, $this->min_fare);
    }
}
