<?php

namespace App\Models;

use App\Services\ComplaintService;
use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A passenger's (or driver's) message to support, optionally about one ride, and the reply.
 * Phase 26: an owner (the TODA or iPasada), a deadline, a record of each step and the
 * passenger's rating of how it was handled.
 */
class SupportTicket extends Model
{
    use HasCustomSoftDeletes, HasUuids;

    public const CATEGORIES = ['RIDE_ISSUE', 'LOST_ITEM', 'PAYMENT', 'SAFETY', 'ACCOUNT', 'OTHER'];

    public const STATUSES = ['OPEN', 'IN_PROGRESS', 'RESOLVED'];

    /** Open tickets one passenger may have at a time, to stop floods. */
    public const MAX_OPEN = 5;

    /** Phase 26: what each step is called in the app and the portal. */
    public const STEP_LABELS = [
        'CREATED' => 'Request received',
        'ASSIGNED' => 'Sent to the team handling it',
        'REPLY' => 'Reply sent',
        'RESOLVED' => 'Resolved',
        'REASSIGNED' => 'Passed to another team',
        'REMINDER' => 'Reminder: deadline near',
        'ESCALATED' => 'Late: iPasada support took over',
        'LATE' => 'Late: flagged to the support lead and on call',
        'LATE_AGAIN' => 'Still late: support lead and on call told again',
        'RATED' => 'Rated',
    ];

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'replied_at' => 'datetime',
            'resolved_at' => 'datetime',
            'due_at' => 'datetime',
            'reminded_at' => 'datetime',
            'escalated_at' => 'datetime',
            'second_alert_at' => 'datetime',
            'rated_at' => 'datetime',
            'rating' => 'integer',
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

    public function toda(): BelongsTo
    {
        return $this->belongsTo(Toda::class, 'toda_id');
    }

    /** The driver the request is about (not set when the driver is the one asking). */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SupportTicketEvent::class, 'support_ticket_id')->orderBy('created_at')->orderBy('id');
    }

    /**
     * What a TODA president may see: requests about the TODA's rides that the TODA owns now, or
     * ride problems iPasada took over. Safety, payment and other requests stay with iPasada.
     */
    public function scopeVisibleToToda($query, ?string $todaId)
    {
        return $query->where('toda_id', $todaId)->whereNotNull('toda_id')
            ->where(fn ($q) => $q->where('owner', 'TODA')->orWhereIn('category', ComplaintService::TODA_CATEGORIES));
    }

    public function isVisibleToToda(?string $todaId): bool
    {
        return $todaId && $this->toda_id === $todaId && ($this->owner === 'TODA' || in_array($this->category, ComplaintService::TODA_CATEGORIES, true));
    }

    public function isLate(): bool
    {
        return $this->status !== 'RESOLVED' && $this->due_at !== null && $this->due_at->isPast();
    }

    public function ownerLabel(): string
    {
        return $this->owner === 'TODA' ? ($this->toda?->name ?? 'Your TODA') : 'iPasada support';
    }

    /** As the app shows it: no staff names, only public steps. */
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
            'owner' => $this->owner,
            'owner_label' => $this->ownerLabel(),
            'due_at' => $this->status === 'RESOLVED' ? null : $this->due_at?->toIso8601String(),
            'is_late' => $this->isLate(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'steps' => $this->events->where('is_public', true)->map(fn (SupportTicketEvent $e) => [
                'kind' => $e->kind,
                'label' => self::STEP_LABELS[$e->kind] ?? $e->kind,
                'note' => $e->note,
                'at' => $e->created_at?->toIso8601String(),
            ])->values(),
            'rating' => $this->rating,
            'rating_comment' => $this->rating_comment,
            'can_rate' => $this->status === 'RESOLVED' && $this->rating === null,
        ];
    }
}
