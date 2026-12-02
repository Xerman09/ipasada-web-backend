<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Book ahead and regular rides (Phase 20).
 * - recurring_rides: a repeat rule ("weekdays at 6:30 AM, home to school") that makes the next
 *   two days' scheduled rides by itself.
 * - scheduled_rides: one ride booked for later. A driver of the pickup's TODA may accept it in
 *   advance. 10 minutes before pickup it becomes a normal booking: straight to that driver if
 *   one accepted, otherwise offered to the terminal line as usual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_rides', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('passenger_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('toda_id')->constrained('todas');
            $table->decimal('pickup_latitude', 10, 7);
            $table->decimal('pickup_longitude', 10, 7);
            $table->string('pickup_address', 255)->nullable();
            $table->decimal('dropoff_latitude', 10, 7);
            $table->decimal('dropoff_longitude', 10, 7);
            $table->string('dropoff_address', 255)->nullable();
            $table->string('pickup_note', 200)->nullable();
            $table->boolean('has_baggage')->default(false);
            $table->json('days');
            $table->time('pickup_time');
            $table->date('ends_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'passenger_id']);
        });

        Schema::create('scheduled_rides', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('passenger_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('recurring_ride_id')->nullable()->constrained('recurring_rides')->nullOnDelete();
            $table->foreignUuid('toda_id')->constrained('todas');
            $table->decimal('pickup_latitude', 10, 7);
            $table->decimal('pickup_longitude', 10, 7);
            $table->string('pickup_address', 255)->nullable();
            $table->decimal('dropoff_latitude', 10, 7);
            $table->decimal('dropoff_longitude', 10, 7);
            $table->string('dropoff_address', 255)->nullable();
            $table->string('pickup_note', 200)->nullable();
            $table->boolean('has_baggage')->default(false);
            $table->decimal('estimated_fare', 10, 2)->nullable();
            $table->timestamp('pickup_at');
            $table->enum('status', ['SCHEDULED', 'DISPATCHED', 'CANCELLED', 'MISSED'])->default('SCHEDULED');
            $table->foreignUuid('driver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('claimed_at')->nullable();
            $table->foreignUuid('booking_id')->nullable()->constrained('bookings')->nullOnDelete();
            $table->timestamp('reminded_at')->nullable();
            $table->string('status_note', 255)->nullable();
            $table->timestamps();

            $table->index(['status', 'pickup_at']);
            $table->index(['toda_id', 'status', 'pickup_at']);
            $table->unique(['recurring_ride_id', 'pickup_at']);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignUuid('scheduled_ride_id')->nullable()->after('trip_id')->constrained('scheduled_rides')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('scheduled_ride_id');
        });
        Schema::dropIfExists('scheduled_rides');
        Schema::dropIfExists('recurring_rides');
    }
};
