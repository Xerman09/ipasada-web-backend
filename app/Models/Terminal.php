<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Traits\HasSpatial;

class Terminal extends Model
{
    use HasCustomSoftDeletes, HasSpatial, HasUuids;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'geofence_radius_meters' => 'integer',
            'location' => Point::class,
        ];
    }

    /** @return BelongsTo<Toda, $this> */
    public function toda(): BelongsTo
    {
        return $this->belongsTo(Toda::class, 'toda_id');
    }

    public function queues(): HasMany
    {
        return $this->hasMany(TerminalQueue::class, 'terminal_id');
    }
}
