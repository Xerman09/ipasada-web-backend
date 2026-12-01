<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** One entry in the data-breach record kept for the National Privacy Commission. */
class DataBreach extends Model
{
    use HasUuids;

    /** Hours after discovery to notify the NPC when serious harm is likely. */
    public const NOTIFY_HOURS = 72;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime', 'discovered_at' => 'datetime', 'npc_notified_at' => 'datetime', 'people_notified_at' => 'datetime',
            'serious_harm_likely' => 'boolean', 'people_affected' => 'integer',
        ];
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function notifyBy(): Carbon
    {
        return $this->discovered_at->copy()->addHours(self::NOTIFY_HOURS);
    }

    /** Serious harm is likely and the NPC has not been told yet. */
    public function npcNoticeOwed(): bool
    {
        return $this->serious_harm_likely && ! $this->npc_notified_at;
    }
}
