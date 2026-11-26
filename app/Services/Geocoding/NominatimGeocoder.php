<?php

namespace App\Services\Geocoding;

use App\Contracts\ReverseGeocoder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Barangay, municipality and province from an OpenStreetMap Nominatim server
 * (GEOCODER_DRIVER=nominatim). Point GEOCODER_URL at a self-hosted instance for
 * production volume; the public server allows about one request per second.
 * Results are cached per ~110 m cell, and the TODA boundary lookup fills any gap.
 */
class NominatimGeocoder implements ReverseGeocoder
{
    public function __construct(private readonly string $baseUrl, private readonly TodaBoundaryGeocoder $fallback) {}

    public function lookup(Point $point): array
    {
        $cell = sprintf('%.3f,%.3f', $point->latitude, $point->longitude);

        $found = Cache::get("geocode:{$cell}") ?? $this->fetch($point);
        if ($found !== null) {
            Cache::put("geocode:{$cell}", $found, now()->addDays(30));   // failures are not cached, so they retry
        }

        $local = $this->fallback->lookup($point);

        return [
            'barangay' => $found['barangay'] ?? null,
            'municipality' => $found['municipality'] ?? $local['municipality'],
            'province' => $found['province'] ?? null,
        ];
    }

    private function fetch(Point $point): ?array
    {
        $response = rescue(fn () => Http::withUserAgent('iTrike/1.0')->acceptJson()->timeout(5)
            ->get(rtrim($this->baseUrl, '/').'/reverse', [
                'format' => 'jsonv2', 'lat' => $point->latitude, 'lon' => $point->longitude, 'zoom' => 18, 'addressdetails' => 1,
            ]), null, report: false);

        if (! $response?->successful()) {
            return null;
        }

        $a = (array) $response->json('address', []);

        // Philippine OSM data tags barangays as quarter/village/suburb and LGUs as city/town/municipality.
        return [
            'barangay' => $a['quarter'] ?? $a['village'] ?? $a['suburb'] ?? $a['neighbourhood'] ?? null,
            'municipality' => $a['city'] ?? $a['town'] ?? $a['municipality'] ?? null,
            'province' => $a['province'] ?? $a['state'] ?? null,
        ];
    }
}
