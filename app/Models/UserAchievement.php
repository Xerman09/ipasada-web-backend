<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One person's progress on one badge, and its reward once earned (Phase 42).
 *
 * @property Carbon|null $earned_at
 * @property Carbon|null $reward_paid_at
 * @property Carbon|null $seen_at
 */
class UserAchievement extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'progress' => 'integer', 'reward_amount' => 'integer', 'from_past_rides' => 'boolean',
            'earned_at' => 'datetime', 'reward_paid_at' => 'datetime', 'seen_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Achievement, $this> */
    public function achievement(): BelongsTo
    {
        return $this->belongsTo(Achievement::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
