<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An outside business that buys ad space in the passenger app. */
class Advertiser extends Model
{
    use HasCustomSoftDeletes, HasUuids;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(AdCampaign::class);
    }
}
