<?php

namespace App\Services;

use App\Models\SystemActivityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

/**
 * Writes the immutable audit trail (system_activity_logs). Rows are insert-only.
 */
class ActivityLoggerService
{
    public function log(string $action, ?Model $model = null, ?array $oldValues = null, ?array $newValues = null): SystemActivityLog
    {
        return SystemActivityLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'model_type' => $model ? $model->getMorphClass() : null,
            'model_id' => $model?->getKey(),
            'old_values' => $oldValues ? $this->scrub($model, $oldValues) : null,
            'new_values' => $newValues ? $this->scrub($model, $newValues) : null,
            'ip_address' => app()->runningInConsole() ? null : Request::ip(),
            'user_agent' => app()->runningInConsole() ? 'console' : Request::userAgent(),
        ]);
    }

    /**
     * Never persist hidden attributes (passwords, tokens, PINs) into the audit trail.
     */
    private function scrub(?Model $model, array $values): array
    {
        $hidden = $model ? $model->getHidden() : [];

        return array_diff_key($values, array_flip(array_merge($hidden, ['password', 'remember_token'])));
    }
}
