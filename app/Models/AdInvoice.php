<?php

namespace App\Models;

use App\Services\AdBillingService;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** Phase 33.8: one advertiser's bill for one month of views and taps. */
class AdInvoice extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'rate_per_1000_views' => 'decimal:2',
            'rate_per_tap' => 'decimal:2',
            'total' => 'decimal:2',
            'due_on' => 'date',
            'paid_at' => 'datetime',
        ];
    }

    public function advertiser(): BelongsTo
    {
        return $this->belongsTo(Advertiser::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(AdInvoiceLine::class);
    }

    /** Called by the gateway service when a GCash / Maya payment of this invoice is confirmed. */
    public function markPaid(GatewayPayment $payment): void
    {
        app(AdBillingService::class)->recordPayment($this, $payment->method, (string) ($payment->payment_ref ?? $payment->id), null);
    }

    public function isOverdue(): bool
    {
        return $this->status === 'ISSUED' && Carbon::parse($this->due_on)->endOfDay()->isPast();
    }
}
