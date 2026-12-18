<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A release of one of the two apps (Task 9.7). The newest active release is what the apps'
 * update popup offers; is_force_update locks the app until the driver or passenger installs it.
 * channel (Phase 41.5) says where it is installed from: an APK download, Google Play or the
 * App Store. Each build asks only about its own channel.
 */
class AppRelease extends Model
{
    use HasCustomSoftDeletes, HasUuids;

    /** app value => what people call it. */
    public const APPS = ['customer' => 'iTrike (passengers)', 'rider' => 'iTrike Rider (drivers)'];

    /** channel value => what people call it. */
    public const CHANNELS = ['apk' => 'APK download', 'play' => 'Google Play', 'app_store' => 'App Store'];

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'version_code' => 'integer',
            'is_force_update' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function scopeLiveFor(Builder $query, string $app, string $channel = 'apk'): Builder
    {
        return $query->where('app', $app)->where('channel', $channel)->where('is_active', true);
    }
}
