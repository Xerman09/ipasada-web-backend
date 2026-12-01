<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person's request about their own data under RA 10173. */
class DataRequest extends Model
{
    use HasUuids;

    public const TYPES = ['COPY' => 'Copy of their data', 'CORRECTION' => 'Correction', 'ERASURE' => 'Erasure (delete account)', 'OBJECTION' => 'Objection to processing'];

    public const CHANNELS = ['APP' => 'App', 'EMAIL' => 'Email', 'PHONE' => 'Phone', 'IN_PERSON' => 'In person', 'LETTER' => 'Letter'];

    /** Days to answer. */
    public const DUE_DAYS = 30;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'due_on' => 'date', 'closed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withoutGlobalScopes();
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
