<?php

namespace Database\Seeders;

use App\Models\SystemConfiguration;
use Illuminate\Database\Seeder;

class SystemConfigurationSeeder extends Seeder
{
    public function run(): void
    {
        $configs = [
            'STANDARD_PASSENGER_CAPACITY' => ['3', 'Maximum passengers per tricycle (weRide pooling cap).'],
            'DEFAULT_COMMISSION_RATE' => ['0.10', 'Platform commission deducted from driver wallet per trip.'],
            'MOCK_GPS_THRESHOLD_METERS' => ['50', 'GPS accuracy threshold before a location fix is rejected.'],
            'GEONAME_RADIUS_DEFAULT_METERS' => ['50', 'Default terminal geofence radius in meters.'],
            'MONEY_APPROVAL_THRESHOLD' => ['500', 'Wallet adjustments and refunds of this many pesos or more need a second admin to approve.'],
        ];

        foreach ($configs as $key => [$value, $description]) {
            SystemConfiguration::updateOrCreate(['key' => $key], ['value' => $value, 'description' => $description]);
        }
    }
}
