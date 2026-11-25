<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Traits\HasSpatial;

/**
 * GPS breadcrumbs; hard-purged after 90 days by itrike:purge-telemetry (RA 10173).
 */
class TripLocationTrack extends Model
{
    use HasUuids, HasSpatial;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'speed_kmh' => 'decimal:2',
            'heading' => 'decimal:2',
            'recorded_at' => 'datetime',
            'location' => Point::class,
        ];
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class, 'trip_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }
}
