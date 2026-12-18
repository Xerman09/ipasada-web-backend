<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Services\TodaAreaService;
use App\Traits\HasCustomSoftDeletes;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;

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
    /** A comma-separated list of Y-m-d dates, or nothing. */
    public const DATE_LIST = '/^\s*(\d{4}-\d{2}-\d{2}\s*(,\s*\d{4}-\d{2}-\d{2}\s*)*)?$/';

    public const SETTINGS = [
        'DEFAULT_COMMISSION_RATE' => ['Commission rate', ['nullable', 'numeric', 'between:0,0.5'], 'Share of each fare charged to the driver’s wallet, for example 0.10 for 10%.'],
        'ERRAND_FEE_PABILI' => ['Pabili fee (₱)', ['nullable', 'integer', 'between:0,500'], 'Added to the fare for buy-and-bring.'],
        'ERRAND_FEE_PADALA' => ['Padala fee (₱)', ['nullable', 'integer', 'between:0,500'], 'Added to the fare for parcels.'],
        // Phase 35.5
        'SUPPORT_DEADLINE_HOURS' => ['Support deadline (hours)', ['nullable', 'integer', 'between:1,336'], 'Hours the TODA or iPasada has to resolve a support request or complaint about a ride here.'],
        'SUPPORT_SAFETY_DEADLINE_HOURS' => ['Safety deadline (hours)', ['nullable', 'integer', 'between:1,168'], 'Hours to resolve a safety concern about a ride here.'],
        // Phase 37.3
        'TODA_OPEN_HOUR' => ['TODA opens (hour)', ['nullable', 'integer', 'between:0,23'], 'Hour (0 to 23) TODA complaint deadlines start counting each day. 0 opens and 24 closes means around the clock.'],
        'TODA_CLOSE_HOUR' => ['TODA closes (hour)', ['nullable', 'integer', 'between:1,24'], 'Hour (1 to 24) TODA complaint deadlines stop counting each day.'],
        'SUPPORT_HOLIDAYS' => ['Town holidays', ['nullable', 'string', 'max:1000', 'regex:'.self::DATE_LIST], 'Extra days here when TODA deadlines pause, such as the town fiesta, added to the list in Configuration. Dates like 2027-01-20, separated by commas.'],
        'REWARD_POINTS_PER_RIDE' => ['Reward points per ride', ['nullable', 'integer', 'between:0,1000'], 'Points a passenger earns for each ride booked in the app here (0 turns points off in this town).'],
        // Phase 38.4
        'REWARD_MONTHLY_BUDGET' => ['Discount budget a month (₱)', ['nullable', 'integer', 'between:0,10000000'], 'Most iPasada pays for passenger discounts on rides here in a month. When reached, new promos, referral gifts and points stop here until the 1st. Empty or 0: only the system budget applies.'],
        'BONUS_MONTHLY_BUDGET' => ['Driver bonus budget a month (₱)', ['nullable', 'integer', 'between:0,10000000'], 'Most iPasada pays for driver bonuses here in a month. When reached, new iPasada bonuses stop here until the 1st. Empty or 0: only the system budget applies.'],
        'STANDARD_PASSENGER_CAPACITY' => ['Passengers per tricycle', ['nullable', 'integer', 'between:1,6'], 'Most passengers on one shared (weRide) tricycle here, as the town ordinance allows.'],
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

    /** The town a TODA is in, or null. */
    public static function ofToda(?string $todaId): ?string
    {
        return $todaId ? Toda::whereKey($todaId)->value('lgu_municipality') : null;
    }

    /**
     * Phase 35.3: the town a person is in. A driver's is their TODA's. A passenger's is where they
     * are now (when known), else their account's town, else the town of their last ride.
     */
    public static function ofUser(User $user, ?Point $at = null): ?string
    {
        if ($user->hasRole(UserRole::DRIVER)) {
            return DB::table('driver_toda_memberships as m')->join('todas as t', 't.id', '=', 'm.toda_id')
                ->where('m.driver_id', $user->id)->where('m.is_active', true)->where('m.is_delete', false)
                ->value('t.lgu_municipality');
        }

        return ($at ? app(TodaAreaService::class)->todaAt($at)?->lgu_municipality : null)
            ?? $user->lgu_municipality
            ?? DB::table('bookings as b')->join('todas as t', 't.id', '=', 'b.toda_id')
                ->where('b.passenger_id', $user->id)->orderByDesc('b.created_at')->value('t.lgu_municipality');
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
