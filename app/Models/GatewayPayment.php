<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Phase 33.2: one GCash / Maya checkout at the gateway, for a ride, a top-up, a Pitaka top-up or an ad invoice. */
class GatewayPayment extends Model
{
    use HasUuids;

    public const RIDE = 'RIDE';

    public const TOPUP = 'TOPUP';

    public const AD_INVOICE = 'AD_INVOICE';

    /** Phase 45.4: a passenger's Pitaka top-up. */
    public const PITAKA_TOPUP = 'PITAKA_TOPUP';

    protected $guarded = ['id'];

    protected $hidden = ['checkout_url'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'fee' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(GatewayRefund::class);
    }

    /** What is left to refund. */
    public function refundable(): float
    {
        return $this->status === 'PAID' ? round((float) $this->amount - (float) $this->refunded_amount, 2) : 0.0;
    }
}
