<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safer rides (Phase 19).
 * - users.auto_share_trips: text the passenger's emergency contacts a live link when each ride
 *   starts (bookings.trip_shared_at makes it once per ride).
 * - ride_checks: "Is everything OK?" asked when a trip stops or leaves its route. Each person on
 *   the trip answers OK or Help; no answer from a passenger in 3 minutes goes to the command center.
 * - trip_messages: chat between a passenger and their driver while the ride is on, so neither
 *   needs the other's phone number. Removed by the retention cleanup.
 * - terminal_queues: a random selfie check during a long shift in line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('auto_share_trips')->default(false)->after('notify_promos');
        });
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('trip_shared_at')->nullable()->after('boarded_at');
        });

        Schema::create('ride_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->enum('reason', ['STATIONARY', 'ROUTE_DEVIATION']);
            $table->enum('status', ['OPEN', 'OK', 'HELP', 'NO_ANSWER', 'CHECKED'])->default('OPEN');
            $table->json('answers')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamp('asked_at');
            $table->timestamp('closed_at')->nullable();
            $table->foreignUuid('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'asked_at']);
            $table->index('trip_id');
        });

        Schema::create('trip_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->foreignUuid('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('sender_role', ['PASSENGER', 'DRIVER']);
            $table->string('body', 300);
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['booking_id', 'created_at']);
        });

        Schema::table('terminal_queues', function (Blueprint $table) {
            $table->timestamp('next_selfie_check_at')->nullable()->after('last_heartbeat_at');
            $table->timestamp('selfie_check_due_at')->nullable()->after('next_selfie_check_at');
        });
    }

    public function down(): void
    {
        Schema::table('terminal_queues', fn (Blueprint $table) => $table->dropColumn(['next_selfie_check_at', 'selfie_check_due_at']));
        Schema::dropIfExists('trip_messages');
        Schema::dropIfExists('ride_checks');
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn('trip_shared_at'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('auto_share_trips'));
    }
};
