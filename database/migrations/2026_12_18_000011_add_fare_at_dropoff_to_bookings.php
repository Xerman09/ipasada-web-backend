<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 39.4: a text booking to a place iPasada does not know has no real drop-off, so the driver
 * enters the fare at drop-off, up to the ordinance fare for the distance driven (fare_ceiling).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->boolean('fare_at_dropoff')->default(false)->after('calculated_fare');
            $table->decimal('fare_ceiling', 8, 2)->nullable()->after('fare_at_dropoff');
            $table->timestamp('fare_set_at')->nullable()->after('fare_ceiling');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn(['fare_at_dropoff', 'fare_ceiling', 'fare_set_at']));
    }
};
