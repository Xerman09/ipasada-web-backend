<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Traits\HasSpatial;

class SosIncident extends Model
{
    use HasCustomSoftDeletes, HasSpatial, HasUuids;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
            'location' => Point::class,
        ];
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class, 'trip_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_user_id');
    }
}
