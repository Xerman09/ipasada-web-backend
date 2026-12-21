<?php

namespace App\Models;

use App\Services\PitakaService;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 45.4: a Pitaka top-up by GCash or Maya, PENDING until the gateway confirms it. */
class PitakaTopup extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passenger_id');
    }

    /** Called by GatewayPaymentService once the gateway confirms the payment (inside its transaction). */
    public function markPaid(GatewayPayment $payment): void
    {
        app(PitakaService::class)->creditTopup($this, $payment);
    }

    /** Called by GatewayPaymentService when the gateway says the payment failed. */
    public function markFailed(GatewayPayment $payment): void
    {
        if ($this->status === 'PENDING') {
            $this->update(['status' => 'FAILED']);
        }
    }
}
