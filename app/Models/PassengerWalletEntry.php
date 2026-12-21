<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Phase 45.2: one peso movement in a Pitaka. Written once: never edited or deleted. */
class PassengerWalletEntry extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Pitaka entries are never changed. Add a new entry instead.'));
        static::deleting(fn () => throw new \LogicException('Pitaka entries are never deleted.'));
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(PassengerWallet::class, 'wallet_id');
    }

    /** The admin who made it, for a credit, debit or refund. */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }
}
