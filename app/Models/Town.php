<?php

namespace App\Models;

use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Phase 28: a town (municipality) iPasada runs in. Everything else names its town by text
 * (todas.lgu_municipality and the like), so the name is the link.
 *
 * - ACTIVE: open; passengers can book in its TODAs.
 * - SETUP: being set up; TODAs, drivers and fares can be added, but no one can book yet.
 * - PAUSED: closed for now (for example during a dispute with the LGU); no bookings.
 */
class Town extends Model
{
    use HasCustomSoftDeletes, HasUuids;

    public const STATUSES = [
        'ACTIVE' => 'Open',
        'SETUP' => 'Being set up',
        'PAUSED' => 'Paused',
    ];

    /**
     * System settings a town may set differently: key => [label, validation rules, help].
     * A town without its own value uses the system setting.
     */
    public const SETTINGS = [
        'DEFAULT_COMMISSION_RATE' => ['Commission rate', ['nullable', 'numeric', 'between:0,0.5'], 'Share of each fare charged to the driver’s wallet, for example 0.10 for 10%.'],
        'ERRAND_FEE_PABILI' => ['Pabili fee (₱)', ['nullable', 'integer', 'between:0,500'], 'Added to the fare for buy-and-bring.'],
        'ERRAND_FEE_PADALA' => ['Padala fee (₱)', ['nullable', 'integer', 'between:0,500'], 'Added to the fare for parcels.'],
    ];

    protected $guarded = ['id', 'is_delete', 'deleted_at', 'deleted_by'];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'launched_on' => 'date',
        ];
    }

    public function copiedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'copied_from_id');
    }

    public function todas(): HasMany
    {
        return $this->hasMany(Toda::class, 'lgu_municipality', 'name');
    }

    /** @return Collection<int, string> every town's name, A to Z */
    public static function names(): Collection
    {
        return self::query()->orderBy('name')->pluck('name');
    }

    /** Adds a town named somewhere new (a TODA created in a town not yet listed), as open. */
    public static function ensure(?string $name): void
    {
        $name = trim((string) $name);
        if ($name !== '' && ! self::withTrashedRecords()->where('name', $name)->exists()) {
            self::create(['name' => $name, 'status' => 'ACTIVE']);
        }
    }

    /** The town's own value for a setting, or null when it uses the system setting. */
    public static function setting(?string $town, string $key): ?string
    {
        if (! $town) {
            return null;
        }
        $value = self::where('name', $town)->value('settings');
        $value = is_string($value) ? json_decode($value, true) : $value;

        return isset($value[$key]) && $value[$key] !== '' ? (string) $value[$key] : null;
    }

    /** Whether passengers can book in this town. A town not listed counts as open. */
    public static function isOpen(?string $town): bool
    {
        if (! $town) {
            return true;
        }
        $status = self::where('name', $town)->value('status');

        return $status === null || $status === 'ACTIVE';
    }

    /** What a passenger is told when the town is not open. */
    public static function closedMessage(string $town): string
    {
        return self::where('name', $town)->value('status') === 'PAUSED'
            ? "iPasada is paused in {$town} for now. Please try again later."
            : "iPasada is not open in {$town} yet. We will let you know when it starts.";
    }

    public function isActive(): bool
    {
        return $this->status === 'ACTIVE';
    }
}
