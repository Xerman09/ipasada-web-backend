<?php

namespace App\Contracts;

use MatanYadaev\EloquentSpatial\Objects\Point;

interface ReverseGeocoder
{
    /**
     * Administrative area of a point. Any part may be null when unknown.
     * Must not throw: booking must never fail because the lookup did.
     *
     * @return array{barangay: ?string, municipality: ?string, province: ?string}
     */
    public function lookup(Point $point): array;
}
