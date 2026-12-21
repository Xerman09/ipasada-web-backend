<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A manual driver-wallet credit or debit, or a passenger refund, with its reason and approvals. */
class MoneyAdjustment extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'decided_at' => 'datetime',
        ];
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    /** Phase 45.9: the passenger whose Pitaka is adjusted. */
    public function passenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passenger_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    /** @return BelongsTo<ErrandRefund, $this> Phase 38.2 */
    public function errandRefund(): BelongsTo
    {
        return $this->belongsTo(ErrandRefund::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function label(): string
    {
        return ['WALLET_CREDIT' => 'Wallet credit', 'WALLET_DEBIT' => 'Wallet debit', 'PASSENGER_REFUND' => 'Passenger refund', 'ITEM_REFUND' => 'Pabili item refund', 'PITAKA_CREDIT' => 'Pitaka credit', 'PITAKA_DEBIT' => 'Pitaka debit'][$this->kind] ?? $this->kind;
    }
}
