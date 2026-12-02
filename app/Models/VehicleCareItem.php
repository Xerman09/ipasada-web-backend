<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A maintenance reminder the driver keeps for their tricycle (Phase 22). */
class VehicleCareItem extends Model
{
    use HasUuids;

    public const KINDS = ['OIL_CHANGE' => 'Oil change', 'BRAKES' => 'Brakes', 'TIRES' => 'Tires', 'REGISTRATION' => 'LTO registration', 'OTHER' => 'Other'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_done_on' => 'date', 'due_on' => 'date', 'every_days' => 'integer', 'every_km' => 'integer', 'last_done_km' => 'integer'];
    }
}
