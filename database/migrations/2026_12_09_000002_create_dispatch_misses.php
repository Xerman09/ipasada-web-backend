<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 32.3: dispatch numbers by town and hour.
 * - bookings.toda_id: the TODA a booking was dispatched in (old rides: their trip's TODA).
 * - dispatch_misses: a ride that found no driver, either none waiting when booked
 *   (NONE_WAITING, no booking is made) or nobody accepted it (NONE_ACCEPTED).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignUuid('toda_id')->nullable()->after('trip_id')->constrained('todas')->nullOnDelete();
            $table->index(['toda_id', 'created_at']);
        });
        DB::table('bookings')->whereNull('toda_id')->whereNotNull('trip_id')->update([
            'toda_id' => DB::raw('(SELECT trips.toda_id FROM trips WHERE trips.id = bookings.trip_id)'),
        ]);

        Schema::create('dispatch_misses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('toda_id')->nullable()->constrained('todas')->nullOnDelete();
            $table->foreignUuid('booking_id')->nullable()->constrained('bookings')->nullOnDelete();
            $table->string('reason', 20);
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispatch_misses');
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropForeign(['toda_id']);
            $table->dropIndex(['toda_id', 'created_at']);
            $table->dropColumn('toda_id');
        });
    }
};
