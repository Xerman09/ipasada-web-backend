<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One ad from an advertiser, shown to passengers in the chosen placements. It shows only while
 * APPROVED, between starts_on and ends_on (and the optional hours), to the chosen TODAs or towns.
 */
class AdCampaign extends Model
{
    use HasCustomSoftDeletes, HasUuids;

    /** Spots in the passenger app (Phase 13). Never during a trip, SOS, sign-up or payment. */
    public const PLACEMENTS = [
        'RIDE_HOME' => 'Ride tab, under the search bar',
        'SEARCHING' => 'While looking for a driver',
        'TRIP_DONE' => 'After the ride, under the summary',
        'ACCOUNT' => 'Account tab, near the bottom',
    ];

    public const PRIORITIES = [3 => 'High', 2 => 'Normal', 1 => 'Low'];

    public const CTA_TYPES = ['NONE' => 'No button', 'LINK' => 'Open a website', 'CALL' => 'Call a number'];

    /** What the "Learn more" button says for each type. */
    public const CTA_LABELS = ['LINK' => 'Learn more', 'CALL' => 'Call now'];

    /** Shown when an ad is submitted and when it is reviewed. */
    public const POLICY = [
        'Gambling, betting, e-sabong, lotteries other than PCSO, or online casinos.',
        'Alcohol, tobacco or vapes aimed at minors, or showing minors with them.',
        'Political or election ads, and religious recruitment.',
        'Misleading claims: fake discounts, "guaranteed" income, miracle cures or health claims without FDA approval.',
        'Loans or investments from companies not registered with the SEC or BSP.',
        'Adult content, weapons, or anything illegal in the Philippines.',
        'Other ride apps, or anything that makes fun of drivers, passengers or a TODA.',
        'Links that ask for passwords, OTPs or payment details.',
    ];

    /** Display statuses (status plus the dates). */
    public const STATES = [
        'DRAFT' => ['Draft', 'bg-slate-100 text-slate-700'],
        'PENDING' => ['Waiting for approval', 'bg-amber-100 text-amber-800'],
        'REJECTED' => ['Rejected', 'bg-red-100 text-red-800'],
        'SCHEDULED' => ['Approved, starts later', 'bg-sky-100 text-sky-800'],
        'LIVE' => ['Live', 'bg-emerald-100 text-emerald-800'],
        'PAUSED' => ['Paused', 'bg-slate-200 text-slate-800'],
        'ENDED' => ['Ended', 'bg-slate-100 text-slate-500'],
    ];

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'placements' => 'array',
            'toda_ids' => 'array',
            'towns' => 'array',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'first_approved_at' => 'datetime',
            'ended_at' => 'datetime',
            'daily_cap' => 'integer',
            'priority' => 'integer',
        ];
    }

    public function advertiser(): BelongsTo
    {
        return $this->belongsTo(Advertiser::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Approved and inside its dates (the hours of the day are checked when an ad is picked). */
    public function scopeLive(Builder $q): Builder
    {
        return $q->where('status', 'APPROVED')->whereDate('starts_on', '<=', today())->whereDate('ends_on', '>=', today());
    }

    /** Filter by display state, matching state(). */
    public function scopeInState(Builder $q, string $state): Builder
    {
        $today = today()->toDateString();

        return match ($state) {
            'LIVE' => $q->live(),
            'SCHEDULED' => $q->where('status', 'APPROVED')->whereDate('starts_on', '>', $today),
            'PAUSED' => $q->where('status', 'PAUSED')->whereDate('ends_on', '>=', $today),
            'ENDED' => $q->where(fn ($q) => $q->where('status', 'ENDED')
                ->orWhere(fn ($q) => $q->whereIn('status', ['APPROVED', 'PAUSED'])->whereDate('ends_on', '<', $today))),
            default => $q->where('status', $state),
        };
    }

    public function state(): string
    {
        if (in_array($this->status, ['APPROVED', 'PAUSED'], true) && $this->ends_on->lt(today())) {
            return 'ENDED';
        }
        if ($this->status === 'APPROVED') {
            return $this->starts_on->gt(today()) ? 'SCHEDULED' : 'LIVE';
        }

        return $this->status;
    }

    public function stateLabel(): string
    {
        return self::STATES[$this->state()][0];
    }

    public function stateClass(): string
    {
        return self::STATES[$this->state()][1];
    }

    /** Content and targeting can be changed until it ends; an approved ad then needs approval again. */
    public function isEditable(): bool
    {
        return $this->state() !== 'ENDED';
    }

    public function needsReapprovalOnEdit(): bool
    {
        return in_array($this->status, ['PENDING', 'APPROVED', 'PAUSED'], true);
    }

    public function imageUrl(): ?string
    {
        return $this->image_path ? route('ads.image', ['campaign' => $this->id, 'v' => $this->updated_at?->timestamp]) : null;
    }

    public function ctaLabel(): ?string
    {
        return self::CTA_LABELS[$this->cta_type] ?? null;
    }

    /** Where the button goes: the https link, or tel: for a number. */
    public function ctaTarget(): ?string
    {
        return match ($this->cta_type) {
            'LINK' => $this->cta_value,
            'CALL' => 'tel:'.preg_replace('/[^\d+]/', '', (string) $this->cta_value),
            default => null,
        };
    }

    public function placementLabels(): array
    {
        return array_values(array_intersect_key(self::PLACEMENTS, array_flip($this->placements ?? [])));
    }

    public function audienceLabel(): string
    {
        $parts = [];
        if ($this->toda_ids) {
            $parts[] = Toda::whereIn('id', $this->toda_ids)->orderBy('code')->pluck('code')->implode(', ');
        }
        if ($this->towns) {
            $parts[] = implode(', ', $this->towns);
        }

        return $parts ? implode(' · ', $parts) : 'All passengers';
    }

    public function hoursLabel(): string
    {
        if (! $this->daily_start_time || ! $this->daily_end_time) {
            return 'All day';
        }
        $f = fn ($t) => Carbon::createFromFormat('H:i:s', strlen($t) === 5 ? $t.':00' : $t)->format('g:i A');

        return $f($this->daily_start_time).' to '.$f($this->daily_end_time);
    }
}
