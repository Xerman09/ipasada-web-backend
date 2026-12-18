<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use MatanYadaev\EloquentSpatial\Traits\HasSpatial;

class Toda extends Model
{
    use HasCustomSoftDeletes, HasSpatial, HasUuids;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    /** Phase 28: a TODA in a town not listed yet adds the town (as open). */
    protected static function booted(): void
    {
        static::saving(fn (Toda $toda) => Town::ensure($toda->lgu_municipality));
    }

    protected function casts(): array
    {
        return [
            'boundary_polygon' => Polygon::class,
            'accreditation_valid_until' => 'date',
            'neighbors_can_help' => 'boolean',
            'pabili_max_budget' => 'integer',
        ];
    }

    public function president(): BelongsTo
    {
        return $this->belongsTo(User::class, 'president_user_id');
    }

    public function terminals(): HasMany
    {
        return $this->hasMany(Terminal::class, 'toda_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(DriverTodaMembership::class, 'toda_id');
    }

    public function fareRules(): HasMany
    {
        return $this->hasMany(FareRule::class, 'toda_id');
    }

    public function peakHourSchedules(): HasMany
    {
        return $this->hasMany(PeakHourSchedule::class, 'toda_id');
    }
}
