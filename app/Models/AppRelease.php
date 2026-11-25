<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AppRelease extends Model
{
    use HasUuids, HasCustomSoftDeletes;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'version_code' => 'integer',
            'is_force_update' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
