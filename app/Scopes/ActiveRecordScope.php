<?php

namespace App\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Global scope for the custom soft-delete mandate: hides rows where is_delete = 1.
 *
 * It also replaces Builder::delete() with an UPDATE, so a mass delete such as
 * Model::where(...)->delete() can never issue a hard SQL DELETE either.
 */
class ActiveRecordScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->getTable().'.is_delete', 0);
    }

    public function extend(Builder $builder): void
    {
        $builder->onDelete(function (Builder $builder) {
            $model = $builder->getModel();

            $columns = [
                'is_delete' => 1,
                'deleted_at' => $model->freshTimestampString(),
                'deleted_by' => Auth::id(),
            ];

            if ($model->usesTimestamps() && $model->getUpdatedAtColumn()) {
                $columns[$model->getUpdatedAtColumn()] = $model->freshTimestampString();
            }

            return $builder->toBase()->update($columns);
        });

        $builder->macro('withTrashedRecords', function (Builder $builder) {
            return $builder->withoutGlobalScope(ActiveRecordScope::class);
        });

        $builder->macro('onlyTrashedRecords', function (Builder $builder) {
            return $builder->withoutGlobalScope(ActiveRecordScope::class)
                ->where($builder->getModel()->getTable().'.is_delete', 1);
        });

        $builder->macro('restoreRecords', function (Builder $builder) {
            return $builder->withoutGlobalScope(ActiveRecordScope::class)->toBase()->update([
                'is_delete' => 0,
                'deleted_at' => null,
                'deleted_by' => null,
            ]);
        });
    }
}
