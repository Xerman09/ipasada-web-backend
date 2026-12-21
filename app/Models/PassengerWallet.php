<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Phase 45: a passenger's Pitaka. The balance only pays for iPasada services and is never cashed out. */
class PassengerWallet extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'held' => 'decimal:2',
            'is_frozen' => 'boolean',
            'frozen_at' => 'datetime',
        ];
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passenger_id');
    }

    public function frozenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'frozen_by');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(PassengerWalletEntry::class, 'wallet_id');
    }

    public function holds(): HasMany
    {
        return $this->hasMany(PassengerWalletHold::class, 'wallet_id');
    }

    /** What can still be spent: the balance less what is held for rides not yet finished. */
    public function available(): float
    {
        return round((float) $this->balance - (float) $this->held, 2);
    }
}
