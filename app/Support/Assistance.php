<?php

namespace App\Support;

use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use Illuminate\Support\Collection;

/**
 * Phase 27: help a passenger may need on a ride, and the matching tag on a driver whose TODA
 * checked they can give it. The same keys are used for both.
 */
final class Assistance
{
    /** Passenger-facing labels. */
    public const NEEDS = [
        'WHEELCHAIR' => 'Wheelchair',
        'SENIOR' => 'Senior, needs help getting on',
        'BAGGAGE' => 'A lot of baggage',
    ];

    /** What the tag on a driver means (set by the TODA president or an admin). */
    public const TAGS = [
        'WHEELCHAIR' => 'Room for a folded wheelchair',
        'SENIOR' => 'Helps older passengers get on and off',
        'BAGGAGE' => 'Has a rack or room for big loads',
    ];

    /** What the driver sees on the offer. */
    public const DRIVER_LABELS = [
        'WHEELCHAIR' => 'Has a folded wheelchair',
        'SENIOR' => 'Senior: help them get on',
        'BAGGAGE' => 'A lot of baggage',
    ];

    /** Pooled rides share the tricycle, so a wheelchair needs a solo ride. */
    public const SOLO_ONLY = ['WHEELCHAIR'];

    /**
     * Phase 36.3: needs a ride waits for a tagged driver for (DISPATCH_WHEELCHAIR_WAIT_SECONDS)
     * before it goes to the first in line. Other needs go to the first in line at once.
     */
    public const WAITS_FOR_TAGGED = ['WHEELCHAIR'];

    /** Whether an approved, active driver of the TODA is tagged for every one of these needs. */
    public static function todaHasTaggedDriver(string $todaId, array $needs): bool
    {
        $query = DriverProfile::query()->where('verification_status', 'APPROVED')
            ->whereIn('user_id', DriverTodaMembership::where('toda_id', $todaId)->where('is_active', true)->select('driver_id'));
        foreach ($needs as $need) {
            $query->whereJsonContains('assistance_tags', $need);
        }

        return $query->exists();
    }

    /** Known keys only, in a fixed order, no repeats; null when empty. */
    public static function normalize(?array $keys): ?array
    {
        $keys = array_values(array_intersect(array_keys(self::NEEDS), $keys ?? []));

        return $keys ?: null;
    }

    /** For the driver's apps: [{key, label}]. */
    public static function forDriver(?array $keys): array
    {
        return array_map(fn ($k) => ['key' => $k, 'label' => self::DRIVER_LABELS[$k]], self::normalize($keys) ?? []);
    }

    public static function label(?array $keys, array $labels = self::NEEDS): ?string
    {
        $keys = self::normalize($keys);

        return $keys ? implode(', ', array_map(fn ($k) => $labels[$k], $keys)) : null;
    }

    /**
     * From driver ids in line order, the first whose tags cover every need, or null.
     *
     * @param  Collection<int, string>  $driverIds
     */
    public static function firstMatchingDriver(Collection $driverIds, array $needs): ?string
    {
        if (! $needs || $driverIds->isEmpty()) {
            return null;
        }
        $tags = DriverProfile::whereIn('user_id', $driverIds)->pluck('assistance_tags', 'user_id')
            ->map(fn ($t) => is_array($t) ? $t : (json_decode((string) $t, true) ?: []));

        return $driverIds->first(fn ($id) => ! array_diff($needs, $tags[$id] ?? []));
    }
}
