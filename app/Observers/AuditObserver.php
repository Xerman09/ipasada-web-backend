<?php

namespace App\Observers;

use App\Services\ActivityLoggerService;
use Illuminate\Database\Eloquent\Model;

/**
 * Attached (via #[ObservedBy]) to User, DriverProfile, Vehicle, Booking, Payment.
 */
class AuditObserver
{
    public function __construct(private ActivityLoggerService $logger) {}

    public function created(Model $model): void
    {
        $this->logger->log('created', $model, null, $model->getAttributes());
    }

    public function updated(Model $model): void
    {
        $changes = $model->getChanges();
        unset($changes[$model->getUpdatedAtColumn()]);

        if ($changes === []) {
            return;
        }

        $this->logger->log('updated', $model, array_intersect_key($model->getOriginal(), $changes), $changes);
    }

    public function deleted(Model $model): void
    {
        $this->logger->log('deleted', $model, null, [
            'is_delete' => true,
            'deleted_at' => (string) $model->deleted_at,
            'deleted_by' => $model->deleted_by,
        ]);
    }
}
