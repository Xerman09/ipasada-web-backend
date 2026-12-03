<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use MatanYadaev\EloquentSpatial\Traits\HasSpatial;

/**
 * Phase 25: a road or area where tricycles may not pick up or drop off (for example a national
 * highway), drawn as a polygon. It can be temporary (a fiesta closure) with a start and end.
 */
class RoadRestriction extends Model
{
    use HasCustomSoftDeletes, HasSpatial, HasUuids;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'area' => Polygon::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /** Switched on and inside its time window right now. */
    public function scopeInForce(Builder $q): Builder
    {
        return $q->where('is_active', true)
            ->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    public function inForce(): bool
    {
        return $this->is_active && (! $this->starts_at || $this->starts_at->lte(now())) && (! $this->ends_at || $this->ends_at->gt(now()));
    }

    /** [[lat, lng], ...] without the closing corner, for the map. */
    public function points(): array
    {
        return collect($this->area?->getGeometries()[0]?->getGeometries() ?? [])
            ->map(fn (Point $p) => [$p->latitude, $p->longitude])->slice(0, -1)->values()->all();
    }

    public function toMap(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'reason' => $this->reason,
            'in_force' => $this->inForce(),
            'until' => $this->ends_at?->toIso8601String(),
            'points' => $this->points(),
        ];
    }
}
