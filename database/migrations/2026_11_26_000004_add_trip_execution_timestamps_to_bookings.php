<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-passenger trip timestamps (Task 6.3). Pooled trips have several pickups, so the
     * driver's arrival (which starts the 5-minute wait used by the no-show rule) is per booking.
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('driver_arrived_at')->nullable()->after('status');
            $table->timestamp('boarded_at')->nullable()->after('driver_arrived_at');
            $table->timestamp('dropped_off_at')->nullable()->after('boarded_at');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['driver_arrived_at', 'boarded_at', 'dropped_off_at']);
        });
    }
};
