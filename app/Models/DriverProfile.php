<?php

namespace App\Models;

use App\Observers\AuditObserver;
use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy([AuditObserver::class])]
class DriverProfile extends Model
{
    use HasCustomSoftDeletes, HasUuids;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'license_expiration_date' => 'date:Y-m-d', // calendar date: serialise as Y-m-d, never a shifted UTC timestamp
            'rejected_at' => 'datetime',
            'rating_avg' => 'decimal:2',
            'total_trips' => 'integer',
            'assistance_tags' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
