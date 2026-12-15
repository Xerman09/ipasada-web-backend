<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 35.2: a passenger waiting for a town to open. */
class TownWaitlist extends Model
{
    use HasUuids;

    protected $table = 'town_waitlist';

    protected $fillable = ['town_id', 'user_id', 'notified_at'];

    protected function casts(): array
    {
        return ['notified_at' => 'datetime'];
    }

    /** @return BelongsTo<Town, $this> */
    public function town(): BelongsTo
    {
        return $this->belongsTo(Town::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
