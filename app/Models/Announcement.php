<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A banner (and optional push) for passengers, drivers, or one TODA's drivers. */
class Announcement extends Model
{
    use HasCustomSoftDeletes, HasUuids;

    public const AUDIENCES = ['EVERYONE' => 'Everyone', 'DRIVERS' => 'Drivers', 'PASSENGERS' => 'Passengers'];

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'pushed_at' => 'datetime',
            'send_push' => 'boolean',
        ];
    }

    public function toda(): BelongsTo
    {
        return $this->belongsTo(Toda::class, 'toda_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Started and not yet ended. */
    public function scopeLive(Builder $q): Builder
    {
        return $q->where('starts_at', '<=', now())->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    public function status(): string
    {
        if ($this->starts_at->isFuture()) {
            return 'SCHEDULED';
        }

        return $this->ends_at && $this->ends_at->isPast() ? 'ENDED' : 'LIVE';
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            'kind' => $this->kind,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
        ];
    }
}
