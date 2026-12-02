<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** "Is everything OK?" asked on a trip that stopped or left its route (Phase 19). */
class RideCheck extends Model
{
    use HasUuids;

    public const REASONS = [
        'STATIONARY' => 'The tricycle has not moved for a while.',
        'ROUTE_DEVIATION' => 'The tricycle is off the usual route.',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'answers' => 'array',
            'asked_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    /** What the apps show: the question, why, and whether this person already answered. */
    public function toApi(User $viewer): array
    {
        return [
            'id' => $this->id,
            'trip_id' => $this->trip_id,
            'reason' => $this->reason,
            'message' => self::REASONS[$this->reason] ?? 'Just checking in.',
            'status' => $this->status,
            'answered' => isset(($this->answers ?? [])[$viewer->id]),
            'asked_at' => $this->asked_at?->toIso8601String(),
        ];
    }
}
