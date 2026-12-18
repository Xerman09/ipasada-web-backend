<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 37.6: the driver is told when a review opens, and can give their side. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conduct_reviews', function (Blueprint $table) {
            $table->timestamp('driver_notified_at')->nullable()->after('ticket_ids');
            $table->text('driver_response')->nullable()->after('driver_notified_at');
            $table->timestamp('driver_responded_at')->nullable()->after('driver_response');
        });
    }

    public function down(): void
    {
        Schema::table('conduct_reviews', function (Blueprint $table) {
            $table->dropColumn(['driver_notified_at', 'driver_response', 'driver_responded_at']);
        });
    }
};
