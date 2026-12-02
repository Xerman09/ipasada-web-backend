<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One fill-up in the driver's fuel log (Phase 22). */
class FuelLog extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['filled_on' => 'date', 'liters' => 'decimal:2', 'amount' => 'decimal:2', 'odometer_km' => 'integer'];
    }
}
