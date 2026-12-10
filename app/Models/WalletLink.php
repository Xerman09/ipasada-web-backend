<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** Phase 33.7: a linked GCash / Maya account. Only a masked hint of the number is kept. */
class WalletLink extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['activated_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function toApi(): array
    {
        return ['id' => $this->id, 'method' => $this->method, 'status' => $this->status, 'account_hint' => $this->account_hint,
            'linked_at' => $this->activated_at ? Carbon::parse($this->activated_at)->toIso8601String() : null];
    }
}
