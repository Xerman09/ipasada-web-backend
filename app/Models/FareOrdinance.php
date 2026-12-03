<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 25: the fare a town ordinance sets for tricycles. The newest one in effect for a town and
 * trip type is the ceiling: TODA fares may not go above it (FareOrdinanceService).
 */
class FareOrdinance extends Model
{
    use HasCustomSoftDeletes, HasUuids;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'base_fare' => 'decimal:2',
            'per_km_rate' => 'decimal:2',
            'night_differential_fee' => 'decimal:2',
            'max_peak_multiplier' => 'decimal:2',
            'base_distance_meters' => 'integer',
            'effective_from' => 'date:Y-m-d',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
