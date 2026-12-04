<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A repeat ride rule, for example weekdays at 6:30 AM from home to school (Phase 20). */
class RecurringRide extends Model
{
    use HasUuids;

    /** ISO weekdays: 1 = Monday ... 7 = Sunday. */
    public const DAY_NAMES = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'days' => 'array',
            'assistance' => 'array',
            'ends_on' => 'date',
            'is_active' => 'boolean',
            'has_baggage' => 'boolean',
        ];
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'passenger_id');
    }

    public function rides(): HasMany
    {
        return $this->hasMany(ScheduledRide::class);
    }

    public function toApi(): array
    {
        $days = collect($this->days)->map(fn ($d) => (int) $d)->sort()->values();

        return [
            'id' => $this->id,
            'days' => $days->all(),
            'days_label' => $days->all() === [1, 2, 3, 4, 5] ? 'Weekdays' : ($days->count() === 7 ? 'Every day' : $days->map(fn ($d) => self::DAY_NAMES[$d])->implode(', ')),
            'pickup_time' => substr((string) $this->pickup_time, 0, 5),
            'pickup' => ['latitude' => (float) $this->pickup_latitude, 'longitude' => (float) $this->pickup_longitude, 'address' => $this->pickup_address],
            'dropoff' => ['latitude' => (float) $this->dropoff_latitude, 'longitude' => (float) $this->dropoff_longitude, 'address' => $this->dropoff_address],
            'assistance' => $this->assistance ?? [],
            'ends_on' => $this->ends_on?->toDateString(),
            'is_active' => $this->is_active,
        ];
    }
}
