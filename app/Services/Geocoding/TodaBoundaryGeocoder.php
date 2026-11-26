<?php

namespace App\Services\Geocoding;

use App\Contracts\ReverseGeocoder;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Offline lookup from the TODA service-area polygons already in the database:
 * a point inside a TODA's boundary gets that TODA's LGU municipality. Barangay and
 * province stay null (TODAs do not store them). Used by default; no external calls.
 */
class TodaBoundaryGeocoder implements ReverseGeocoder
{
    public function lookup(Point $point): array
    {
        $row = rescue(fn () => DB::selectOne(
            "SELECT lgu_municipality FROM todas
             WHERE is_delete = 0 AND ST_Contains(boundary_polygon, ST_GeomFromText(?, 4326, 'axis-order=long-lat'))
             LIMIT 1",
            ["POINT({$point->longitude} {$point->latitude})"],
        ), null, report: true);

        return ['barangay' => null, 'municipality' => $row?->lgu_municipality, 'province' => null];
    }
}
