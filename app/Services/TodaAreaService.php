<?php

namespace App\Services;

use App\Exceptions\DispatchException;
use App\Models\Toda;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * TODA areas. A TODA's franchise lets it pick up passengers only inside its own area, so the
 * TODA whose drawn boundary holds the pickup point is the one that serves the ride. Drop-offs
 * may be anywhere. When that TODA has no driver waiting and has switched on "neighbours can
 * help", the other TODAs of the same town may take the ride.
 */
class TodaAreaService
{
    public const OUTSIDE_AREA_MESSAGE = 'No iPasada TODA picks up at this spot yet. Move the pickup inside a TODA\'s area.';

    /** The TODA whose area holds the point. If areas overlap, the smallest area wins. */
    public function todaAt(Point $point): ?Toda
    {
        $id = DB::selectOne(
            "SELECT id FROM todas WHERE is_delete = 0 AND ST_Contains(boundary_polygon, ST_GeomFromText(?, 4326, 'axis-order=long-lat'))
             ORDER BY ST_Area(boundary_polygon) LIMIT 1",
            [self::wkt($point)],
        )?->id;

        return $id ? Toda::find($id) : null;
    }

    /** @throws DispatchException OUTSIDE_SERVICE_AREA (422) when no TODA's area holds the pickup */
    public function todaAtOrFail(Point $pickup): Toda
    {
        return $this->todaAt($pickup)
            ?? throw new DispatchException(DispatchException::OUTSIDE_SERVICE_AREA, self::OUTSIDE_AREA_MESSAGE, 422);
    }

    public function contains(Toda $toda, Point $point): bool
    {
        return (bool) DB::selectOne(
            "SELECT ST_Contains(boundary_polygon, ST_GeomFromText(?, 4326, 'axis-order=long-lat')) AS inside FROM todas WHERE id = ?",
            [self::wkt($point), $toda->id],
        )?->inside;
    }

    /**
     * TODAs that may take a pickup in this TODA's area when it has no driver waiting: the other
     * TODAs of its town, but only if it has switched on "neighbours can help".
     *
     * @return list<string>
     */
    public function neighborIds(Toda $toda): array
    {
        if (! $toda->neighbors_can_help) {
            return [];
        }

        return Toda::where('lgu_municipality', $toda->lgu_municipality)->whereKeyNot($toda->id)->pluck('id')->all();
    }

    /**
     * Mistakes in the drawn areas that stop rides from being served correctly: an open terminal
     * outside its own TODA's area, and two TODA areas that overlap (sharing an edge is fine).
     *
     * @param  Collection<int, string>|null  $todaIds  limit the check to these TODAs (admins per town);
     *                                                 an overlap shows only when both TODAs are among them
     * @return list<string>
     */
    public function problems(?Collection $todaIds = null): array
    {
        $limit = fn (string $column) => $todaIds === null ? ['', []]
            : [$todaIds->isEmpty() ? ' AND 1 = 0' : " AND {$column} IN (".implode(',', array_fill(0, $todaIds->count(), '?')).')', $todaIds->values()->all()];

        [$sql, $bindings] = $limit('d.id');
        $terminals = DB::select(
            "SELECT t.name AS terminal, d.name AS toda FROM terminals t JOIN todas d ON d.id = t.toda_id
             WHERE t.is_delete = 0 AND t.is_active = 1 AND d.is_delete = 0 AND NOT ST_Contains(d.boundary_polygon, t.location){$sql}
             ORDER BY d.name, t.name",
            $bindings,
        );

        [$sqlA, $bindingsA] = $limit('a.id');
        [$sqlB, $bindingsB] = $limit('b.id');
        $overlaps = DB::select(
            "SELECT a.name AS first, b.name AS second FROM todas a JOIN todas b ON a.id < b.id
             WHERE a.is_delete = 0 AND b.is_delete = 0
               AND ST_Intersects(a.boundary_polygon, b.boundary_polygon) AND NOT ST_Touches(a.boundary_polygon, b.boundary_polygon)
               AND (1 = 1{$sqlA}) AND (1 = 1{$sqlB})
             ORDER BY a.name, b.name",
            [...$bindingsA, ...$bindingsB],
        );

        return [
            ...array_map(fn ($r) => "{$r->terminal} is outside the area of {$r->toda}. Rides near it can't be sent there until the area or the terminal is moved.", $terminals),
            ...array_map(fn ($r) => "The areas of {$r->first} and {$r->second} overlap. A pickup in the overlap goes to the smaller area; redraw them so they only share an edge.", $overlaps),
        ];
    }

    private static function wkt(Point $point): string
    {
        return sprintf('POINT(%F %F)', $point->longitude, $point->latitude);
    }
}
