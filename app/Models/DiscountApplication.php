<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A passenger's request for a senior, PWD or student fare discount, with a photo of the ID. */
class DiscountApplication extends Model
{
    use HasCustomSoftDeletes, HasUuids;

    public const TYPES = ['SENIOR', 'PWD', 'STUDENT'];

    public const LABELS = ['SENIOR' => 'Senior citizen', 'PWD' => 'Person with disability (PWD)', 'STUDENT' => 'Student'];

    /** RA 9994: senior citizens are 60 or older. */
    public const SENIOR_AGE = 60;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'id_expires_on' => 'date:Y-m-d',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** As the passenger app shows it. */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'discount_type' => $this->discount_type,
            'id_number_last4' => $this->id_number_last4,
            'id_expires_on' => $this->id_expires_on?->format('Y-m-d'),
            'status' => $this->status,
            'rejection_reason' => $this->rejection_reason,
            'submitted_at' => $this->created_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
        ];
    }
}
