<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            SystemConfigurationSeeder::class,
            SuperAdminSeeder::class,
            SampleTodaAndFareSeeder::class,
            ContentSeeder::class,
            AchievementSeeder::class,
            AppSeasonSeeder::class,
        ]);

        // Demo drivers, queues, trips and SOS for exploring the portals locally.
        if (app()->environment('local')) {
            $this->call(DemoDataSeeder::class);
        }
    }
}
