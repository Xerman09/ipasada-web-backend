<?php

namespace App\Traits;

use App\Scopes\ActiveRecordScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Custom soft-delete mandate for every mutable table.
 *
 * Columns: is_delete TINYINT(1) DEFAULT 0, deleted_at TIMESTAMP NULL, deleted_by CHAR(36) NULL.
 * $model->delete() performs an UPDATE (never a SQL DELETE). Hard deletes are not offered.
 *
 * @method static Builder withTrashedRecords()
 * @method static Builder onlyTrashedRecords()
 */
trait HasCustomSoftDeletes
{
    public static function bootHasCustomSoftDeletes(): void
    {
        static::addGlobalScope(new ActiveRecordScope);
    }

    public function initializeHasCustomSoftDeletes(): void
    {
        $this->mergeCasts([
            'is_delete' => 'boolean',
            'deleted_at' => 'datetime',
        ]);
    }

    /**
     * Replaces Eloquent's hard delete with an UPDATE that flags the record.
     */
    protected function performDeleteOnModel(): void
    {
        $time = $this->freshTimestamp();

        $columns = [
            'is_delete' => 1,
            'deleted_at' => $this->fromDateTime($time),
            'deleted_by' => Auth::id(),
        ];

        $this->is_delete = true;
        $this->deleted_at = $time;
        $this->deleted_by = $columns['deleted_by'];

        if ($this->usesTimestamps() && ! is_null($this->getUpdatedAtColumn())) {
            $this->{$this->getUpdatedAtColumn()} = $time;
            $columns[$this->getUpdatedAtColumn()] = $this->fromDateTime($time);
        }

        $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->update($columns);

        $this->syncOriginalAttributes(array_keys($columns));
    }

    public function restoreRecord(): bool
    {
        $this->is_delete = false;
        $this->deleted_at = null;
        $this->deleted_by = null;

        return $this->save();
    }

    public function isTrashedRecord(): bool
    {
        return (bool) $this->is_delete;
    }

    public static function withTrashedRecords(): Builder
    {
        return static::query()->withoutGlobalScope(ActiveRecordScope::class);
    }

    public static function onlyTrashedRecords(): Builder
    {
        $model = new static;

        return static::withTrashedRecords()->where($model->getTable().'.is_delete', 1);
    }
}
