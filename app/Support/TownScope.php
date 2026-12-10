<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\DiscountApplication;
use App\Models\DriverProfile;
use App\Models\FraudFlag;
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
 *
 * Phase 35.6: passengers, discount checks and fraud flags follow the person's town where one is
 * known: a passenger's towns are those of the TODAs they have ridden with (or their account's
 * town). Someone with no known town stays open to every admin. Driver bonuses follow their TODA;
 * a bonus for every TODA can be seen but only changed by an admin who covers every town.
 * Settings and content (ads, promo codes, announcements, help pages) stay open to every admin:
 * they are system-wide, and an ad already names the towns it runs in.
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

    /**
     * Phase 35.6: limit a query on a column that holds a person's user id to people in this
     * admin's towns, plus people with no known town yet (a new passenger with no rides).
     */
    public static function whereUser(Builder $query, ?User $user, string $column = 'user_id'): Builder
    {
        $ids = self::todaIds($user);
        if ($ids === null) {
            return $query;
        }
        $towns = self::towns($user);

        return $query->where(fn (Builder $q) => $q
            ->whereIn($column, fn ($s) => $s->select('driver_id')->from('driver_toda_memberships')->whereIn('toda_id', $ids))
            ->orWhereIn($column, fn ($s) => $s->select('passenger_id')->from('bookings')->whereIn('toda_id', $ids))
            ->orWhereIn($column, fn ($s) => $s->select('id')->from('users')->whereIn('lgu_municipality', $towns))
            ->orWhere(fn (Builder $none) => $none
                ->whereNotIn($column, fn ($s) => $s->select('driver_id')->from('driver_toda_memberships'))
                ->whereNotIn($column, fn ($s) => $s->select('passenger_id')->from('bookings')->whereNotNull('toda_id'))
                ->whereNotIn($column, fn ($s) => $s->select('id')->from('users')->whereNotNull('lgu_municipality'))));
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
            return $model->hasRole('DRIVER') || $model->hasRole('PASSENGER') ? self::userTowns($model->id) : null;
        }
        if ($model instanceof DiscountApplication) {
            return self::userTowns($model->user_id);
        }
        if ($model instanceof FraudFlag) {
            $towns = collect([$model->user_id, $model->related_user_id])->filter()->flatMap(fn ($id) => self::userTowns($id) ?? [])->unique()->values();

            return $towns->isEmpty() ? null : $towns;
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

    /**
     * Phase 35.6: a person's towns: a driver's TODAs', the TODAs a passenger has ridden with, and
     * their account's town. Null when none is known.
     */
    private static function userTowns(?string $userId): ?Collection
    {
        if (! $userId) {
            return null;
        }
        $towns = collect(self::driverTowns($userId) ?? [])
            ->merge(Toda::whereIn('id', fn ($q) => $q->select('toda_id')->from('bookings')->where('passenger_id', $userId)->whereNotNull('toda_id'))->pluck('lgu_municipality'))
            ->push(User::withoutGlobalScopes()->whereKey($userId)->value('lgu_municipality'))
            ->filter()->unique()->values();

        return $towns->isEmpty() ? null : $towns;
    }

    /** A driver belongs to the towns of their TODAs; one not yet in any TODA belongs to none. */
    private static function driverTowns(string $userId): ?Collection
    {
        $towns = Toda::whereIn('id', fn ($q) => $q->select('toda_id')->from('driver_toda_memberships')->where('driver_id', $userId))
            ->pluck('lgu_municipality')->filter()->values();

        return $towns->isEmpty() ? null : $towns;
    }
}
