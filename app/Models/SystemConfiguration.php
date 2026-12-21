<?php

namespace App\Models;

use App\Services\AchievementService;
use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class SystemConfiguration extends Model
{
    use HasCustomSoftDeletes, HasUuids;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected static function booted(): void
    {
        // Phase 42: the first time badges are turned on, their rewards start.
        static::saved(function (SystemConfiguration $config) {
            if ($config->key === AchievementService::SWITCH && $config->value === '1' && AchievementService::launchedAt() === null) {
                self::where('key', AchievementService::LAUNCHED)->update(['value' => now()->timezone('Asia/Manila')->format('Y-m-d H:i:s')]);
            }
        });
    }
}
