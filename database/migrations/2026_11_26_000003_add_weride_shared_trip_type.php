<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * WERIDE_SHARED (Task 6.1): en-route pooling, where a booking can join a shared trip
     * already moving along the same corridor. WERIDE stays terminal-only pooling.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE trips MODIFY trip_type ENUM('IRIDE', 'WERIDE', 'WERIDE_SHARED') NOT NULL");
        DB::statement("ALTER TABLE bookings MODIFY trip_type ENUM('IRIDE', 'WERIDE', 'WERIDE_SHARED') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("UPDATE trips SET trip_type = 'WERIDE' WHERE trip_type = 'WERIDE_SHARED'");
        DB::statement("UPDATE bookings SET trip_type = 'WERIDE' WHERE trip_type = 'WERIDE_SHARED'");
        DB::statement("ALTER TABLE trips MODIFY trip_type ENUM('IRIDE', 'WERIDE') NOT NULL");
        DB::statement("ALTER TABLE bookings MODIFY trip_type ENUM('IRIDE', 'WERIDE') NOT NULL");
    }
};
