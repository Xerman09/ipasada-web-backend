<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\FareRule;
use App\Models\PeakHourSchedule;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;

class SampleTodaAndFareSeeder extends Seeder
{
    private const SRID = 4326;

    public function run(): void
    {
        // Sample terminal centre (lat, lng) – replace with real LGU data.
        [$lat, $lng] = [14.0697, 121.3253];

        $president = User::updateOrCreate(
            ['phone_number' => '+639000000001'],
            [
                'full_name' => 'Sample TODA President',
                'password' => Hash::make(Str::random(32)), // OTP login only
                'role' => UserRole::TODA_PRESIDENT,
                'phone_verified_at' => now(),
            ],
        );

        $d = 0.01; // ~1.1 km box around the terminal
        $boundary = new Polygon([
            new LineString([
                new Point($lat - $d, $lng - $d, self::SRID),
                new Point($lat - $d, $lng + $d, self::SRID),
                new Point($lat + $d, $lng + $d, self::SRID),
                new Point($lat + $d, $lng - $d, self::SRID),
                new Point($lat - $d, $lng - $d, self::SRID),
            ], self::SRID),
        ], self::SRID);

        $toda = Toda::updateOrCreate(
            ['code' => 'SPL-POB-01'],
            [
                'name' => 'Sample Poblacion TODA',
                'lgu_municipality' => 'Sample Municipality',
                'boundary_polygon' => $boundary,
                'president_user_id' => $president->id,
            ],
        );

        $president->update(['toda_id' => $toda->id]);

        Terminal::updateOrCreate(
            ['toda_id' => $toda->id, 'name' => 'Poblacion Public Market Terminal'],
            [
                'location' => new Point($lat, $lng, self::SRID),
                'geofence_radius_meters' => 50,
                'is_active' => true,
            ],
        );

        $fares = [
            'IRIDE' => ['base_fare' => 15.00, 'base_distance_meters' => 1000, 'per_km_rate' => 5.00, 'night_differential_fee' => 5.00],
            'WERIDE' => ['base_fare' => 12.00, 'base_distance_meters' => 1000, 'per_km_rate' => 3.00, 'night_differential_fee' => 3.00],
        ];

        foreach ($fares as $type => $rule) {
            FareRule::updateOrCreate(['toda_id' => $toda->id, 'trip_type' => $type], $rule + ['is_active' => true]);
        }

        // Weekday morning and evening rush hours (1 = Monday ... 5 = Friday).
        foreach (range(1, 5) as $day) {
            foreach ([['06:00:00', '09:00:00'], ['17:00:00', '20:00:00']] as [$start, $end]) {
                PeakHourSchedule::updateOrCreate(
                    ['toda_id' => $toda->id, 'day_of_week' => $day, 'start_time' => $start],
                    ['end_time' => $end, 'multiplier' => 1.20, 'is_active' => true],
                );
            }
        }
    }
}
