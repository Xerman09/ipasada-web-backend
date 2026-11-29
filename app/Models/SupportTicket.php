<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A passenger's message to iPasada support, optionally about one ride, and the reply. */
class SupportTicket extends Model
{
    use HasCustomSoftDeletes, HasUuids;

    public const CATEGORIES = ['RIDE_ISSUE', 'LOST_ITEM', 'PAYMENT', 'SAFETY', 'ACCOUNT', 'OTHER'];

    public const STATUSES = ['OPEN', 'IN_PROGRESS', 'RESOLVED'];

    /** Open tickets one passenger may have at a time, to stop floods. */
    public const MAX_OPEN = 5;

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'replied_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id');
    }

    public function repliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replied_by');
    }

    /** As the passenger app shows it (no staff names). */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'category' => $this->category,
            'message' => $this->message,
            'booking_id' => $this->booking_id,
            'status' => $this->status,
            'reply' => $this->reply,
            'replied_at' => $this->replied_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
