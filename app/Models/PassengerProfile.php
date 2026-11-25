<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PassengerProfile extends Model
{
    use HasUuids, HasCustomSoftDeletes;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'discount_id_verified' => 'boolean',
            'unpaid_penalty_balance' => 'decimal:2',
            'no_show_strike_count' => 'integer',
            'is_suspended' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
