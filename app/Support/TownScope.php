<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\DriverProfile;
use App\Models\Toda;
use App\Models\Town;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Admins per town. A super admin, and an admin with no towns assigned, cover every town
 * (towns() returns null). An admin with towns assigned only sees and opens records in those
 * towns: the TODAs there, their terminals, trips and drivers, and the town's ordinances and roads.
 * Records with no town (passengers, settings, content) stay open to every admin.
 */
final class TownScope
{
    /** The town names this user is limited to, or null for every town. */
    public static function towns(?User $user): ?Collection
    {
        if (! $user || ! $user->hasRole('ADMIN') || $user->hasRole('SUPER_ADMIN')) {
            return null;
        }

        $names = $user->assignedTowns->sortBy('name')->pluck('name')->values();

        return $names->isEmpty() ? null : $names;
    }

    public static function limited(?User $user): bool
    {
        return self::towns($user) !== null;
    }

    /** Town names this user may pick in a form or filter. */
    public static function names(?User $user): Collection
    {
        return self::towns($user) ?? Town::names();
    }

    public static function allowsTown(?User $user, ?string $town): bool
    {
        $towns = self::towns($user);

        return $towns === null || ($town !== null && $towns->contains($town));
    }

    /** TODA ids in this user's towns, or null for every TODA. */
    public static function todaIds(?User $user): ?Collection
    {
        $towns = self::towns($user);

        return $towns === null ? null : Toda::whereIn('lgu_municipality', $towns)->pluck('id');
    }

    /**
     * For report filters: the TODA ids this admin is limited to (never empty, so a filter on it
     * always applies), or null for every TODA.
     *
     * @return list<string>|null
     */
    public static function todaFilter(?User $user): ?array
    {
        $ids = self::todaIds($user);

        return $ids === null ? null : ($ids->isEmpty() ? ['none'] : $ids->all());
    }

    /** A TODA picked in a filter, when it exists and this user may see it. */
    public static function pickToda(?User $user, mixed $id): ?string
    {
        $id = is_string($id) && $id !== '' ? Toda::whereKey($id)->value('id') : null;
        $ids = self::todaIds($user);

        return $id && ($ids === null || $ids->contains($id)) ? $id : null;
    }

    /** Limit a query on a column that holds a driver's user id to drivers in this admin's towns. */
    public static function whereDriver(Builder $query, ?User $user, string $column = 'driver_id'): Builder
    {
        $ids = self::todaIds($user);

        return $ids === null ? $query : $query->whereIn($column, fn ($q) => $q->select('driver_id')->from('driver_toda_memberships')->whereIn('toda_id', $ids));
    }

    /** Limit a query on a column that holds a town name. */
    public static function whereTown(Builder $query, ?User $user, string $column = 'lgu_municipality'): Builder
    {
        $towns = self::towns($user);

        return $towns === null ? $query : $query->whereIn($column, $towns);
    }

    /** Limit a query on a column that holds a TODA id. */
    public static function whereToda(Builder $query, ?User $user, string $column = 'toda_id'): Builder
    {
        $ids = self::todaIds($user);

        return $ids === null ? $query : $query->whereIn($column, $ids);
    }

    /** Whether a record (bound from the URL) is in one of this user's towns. */
    public static function allowsModel(?User $user, Model $model): bool
    {
        if (self::towns($user) === null) {
            return true;
        }

        $towns = self::townsOf($model);

        return $towns === null || $towns->intersect(self::towns($user))->isNotEmpty();
    }

    /** The towns a record belongs to, or null when it has none (it is then open to every admin). */
    private static function townsOf(Model $model): ?Collection
    {
        if ($model instanceof Town) {
            return collect([$model->name]);
        }
        if ($model instanceof Booking) {
            return $model->trip ? self::todaTowns([$model->trip->toda_id]) : null;
        }
        if ($model instanceof DriverProfile) {
            return self::driverTowns($model->user_id);
        }
        if ($model instanceof User) {
            return $model->hasRole('DRIVER') ? self::driverTowns($model->id) : null;
        }

        $attributes = $model->getAttributes();
        if (array_key_exists('lgu_municipality', $attributes)) {
            return $model->lgu_municipality ? collect([$model->lgu_municipality]) : null;
        }
        if (array_key_exists('toda_id', $attributes)) {
            return $model->toda_id ? self::todaTowns([$model->toda_id]) : null;
        }
        if (array_key_exists('terminal_id', $attributes)) {
            return $model->terminal_id && $model->terminal ? self::todaTowns([$model->terminal->toda_id]) : null;
        }
        if (array_key_exists('driver_id', $attributes)) {
            return $model->driver_id ? self::driverTowns($model->driver_id) : null;
        }
        if (array_key_exists('trip_id', $attributes)) {
            $todaId = $model->trip_id ? Trip::whereKey($model->trip_id)->value('toda_id') : null;

            return $todaId ? self::todaTowns([$todaId]) : null;
        }

        return null;
    }

    private static function todaTowns(array $todaIds): Collection
    {
        return Toda::withoutGlobalScopes()->whereIn('id', $todaIds)->pluck('lgu_municipality')->filter()->values();
    }

    /** A driver belongs to the towns of their TODAs; one not yet in any TODA belongs to none. */
    private static function driverTowns(string $userId): ?Collection
    {
        $towns = Toda::whereIn('id', fn ($q) => $q->select('toda_id')->from('driver_toda_memberships')->where('driver_id', $userId))
            ->pluck('lgu_municipality')->filter()->values();

        return $towns->isEmpty() ? null : $towns;
    }
}
