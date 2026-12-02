<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A goal, streak or boost for drivers (Phase 22). A null toda_id means every TODA. */
class DriverIncentive extends Model
{
    use HasUuids;

    public const KINDS = ['GOAL' => 'Goal', 'STREAK' => 'Streak', 'BOOST' => 'Boost'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'target_rides' => 'integer',
            'streak_days' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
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

    public function awards(): HasMany
    {
        return $this->hasMany(IncentiveAward::class, 'incentive_id');
    }

    /** Running now: switched on, started, and not yet ended. */
    public function scopeRunning($query)
    {
        return $query->where('is_active', true)->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /** For a driver in any of these TODAs: iPasada-wide ones plus their TODAs' own. */
    public function scopeForTodas($query, array $todaIds)
    {
        return $query->where(fn ($q) => $q->whereNull('toda_id')->orWhereIn('toda_id', $todaIds));
    }

    /** @return list<int> 0 (Sunday) to 6 */
    public function boostDays(): array
    {
        return filled($this->boost_days) ? array_map('intval', explode(',', $this->boost_days)) : [];
    }

    public function isRunning(): bool
    {
        return $this->is_active && $this->starts_at->lte(now()) && (! $this->ends_at || $this->ends_at->gt(now()));
    }

    /** A boost pays at this moment: running, and inside its weekly hours if it has them. */
    public function boostsAt(\DateTimeInterface $at): bool
    {
        $at = CarbonImmutable::instance($at)->timezone(config('app.timezone'));
        if ($this->kind !== 'BOOST' || ! $this->is_active || $this->starts_at->gt($at) || ($this->ends_at && $this->ends_at->lte($at))) {
            return false;
        }
        if ($this->boostDays() && ! in_array($at->dayOfWeek, $this->boostDays(), true)) {
            return false;
        }
        if ($this->boost_from && $this->boost_to) {
            $t = $at->format('H:i:s');

            return $this->boost_from <= $this->boost_to ? ($t >= $this->boost_from && $t < $this->boost_to) : ($t >= $this->boost_from || $t < $this->boost_to);
        }

        return true;
    }

    /** Plain words for the portal and the app, e.g. "₱50 for 20 passengers in a day". */
    public function describe(): string
    {
        $peso = '₱'.rtrim(rtrim(number_format((float) $this->amount, 2), '0'), '.');

        return match ($this->kind) {
            'GOAL' => "{$peso} for {$this->target_rides} passengers in a ".($this->period === 'WEEK' ? 'week' : 'day'),
            'STREAK' => "{$peso} for {$this->target_rides} passengers a day, {$this->streak_days} days in a row",
            'BOOST' => "{$peso} extra per passenger".$this->boostHours(),
        };
    }

    public function boostHours(): string
    {
        $names = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        $days = $this->boostDays();
        $dayText = ! $days || count($days) === 7 ? '' : ' on '.implode(', ', array_map(fn ($d) => $names[$d], $days));
        $hours = $this->boost_from && $this->boost_to
            ? ', '.Carbon::createFromFormat('H:i:s', $this->boost_from)->format('g:i A').' to '.Carbon::createFromFormat('H:i:s', $this->boost_to)->format('g:i A')
            : '';

        return $dayText.$hours;
    }
}
