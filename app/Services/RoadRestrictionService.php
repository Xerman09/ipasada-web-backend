<?php

namespace App\Services;

use App\Exceptions\DispatchException;
use App\Models\RoadRestriction;
use Illuminate\Support\Collection;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Phase 25: roads and areas where the town does not allow tricycles to pick up or drop off. A
 * booking or fare estimate with a pin inside one in force is refused with a clear reason, so the
 * passenger moves the pin to a side street.
 */
class RoadRestrictionService
{
    /** The restriction in force at this spot, if any. */
    public function at(Point $p): ?RoadRestriction
    {
        return RoadRestriction::query()->inForce()
            ->whereRaw("ST_Contains(area, ST_GeomFromText(?, 4326, 'axis-order=long-lat'))", [sprintf('POINT(%F %F)', $p->longitude, $p->latitude)])
            ->first();
    }

    /** @throws DispatchException ROAD_RESTRICTED (422) when either pin is on a restricted road */
    public function assertAllowed(Point $pickup, Point $dropoff): void
    {
        foreach (['pickup' => $pickup, 'drop-off' => $dropoff] as $which => $point) {
            if ($r = $this->at($point)) {
                throw new DispatchException(DispatchException::ROAD_RESTRICTED,
                    "Tricycles may not stop on {$r->name}".($r->reason ? " ({$r->reason})" : '').". Move the {$which} pin to a side street.", 422);
            }
        }
    }

    /** Restrictions of a town for the map, newest first. */
    public function forTown(string $town, bool $onlyInForce = false): Collection
    {
        return RoadRestriction::where('lgu_municipality', $town)
            ->when($onlyInForce, fn ($q) => $q->inForce())
            ->latest()->get();
    }
}
