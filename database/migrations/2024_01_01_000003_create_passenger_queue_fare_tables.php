<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passenger_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users');
            $table->enum('kyc_tier', ['TIER_1_BASIC', 'TIER_2_VERIFIED'])->default('TIER_1_BASIC');
            $table->enum('discount_type', ['NONE', 'SENIOR', 'PWD', 'STUDENT'])->default('NONE');
            $table->string('discount_id_number', 50)->nullable();
            $table->boolean('discount_id_verified')->default(false);
            $table->string('discount_id_document_path', 512)->nullable();
            $table->decimal('unpaid_penalty_balance', 8, 2)->default(0.00);
            $table->integer('no_show_strike_count')->default(0);
            $table->boolean('is_suspended')->default(false);
            $table->customSoftDeletes();
            $table->timestamps();
        });

        Schema::create('terminal_queues', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('terminal_id')->constrained('terminals');
            $table->foreignUuid('driver_id')->constrained('users');
            $table->integer('queue_position');
            $table->enum('status', ['WAITING', 'OFFERED', 'ON_TRIP', 'OFFLINE', 'SUSPENDED'])->default('WAITING');
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            // A driver may hold only one live (WAITING/OFFERED) queue slot anywhere.
            $table->char('active_queue_driver_virtual', 36)->nullable()
                ->virtualAs("IF(status IN ('WAITING', 'OFFERED') AND is_delete = 0, driver_id, NULL)");
            $table->customSoftDeletes();
            $table->timestamps();

            $table->unique('active_queue_driver_virtual', 'unique_active_driver_queue');
            $table->index(['terminal_id', 'status', 'queue_position']);
        });

        Schema::create('queue_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('terminal_id')->constrained('terminals');
            $table->foreignUuid('driver_id')->constrained('users');
            $table->string('event', 50);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['terminal_id', 'created_at']);
        });

        Schema::create('fare_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('toda_id')->constrained('todas');
            $table->enum('trip_type', ['IRIDE', 'WERIDE']);
            $table->decimal('base_fare', 8, 2);
            $table->integer('base_distance_meters');
            $table->decimal('per_km_rate', 8, 2);
            $table->decimal('night_differential_fee', 8, 2)->default(0.00);
            $table->boolean('is_active')->default(true);
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index(['toda_id', 'trip_type', 'is_active']);
        });

        Schema::create('peak_hour_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('toda_id')->constrained('todas');
            $table->tinyInteger('day_of_week'); // 0 = Sunday ... 6 = Saturday
            $table->time('start_time');
            $table->time('end_time');
            $table->decimal('multiplier', 3, 2)->default(1.20);
            $table->boolean('is_active')->default(true);
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index(['toda_id', 'day_of_week']);
        });

        Schema::create('destination_qr_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('toda_id')->constrained('todas');
            $table->enum('qr_type', ['DESTINATION_LANDMARK', 'TERMINAL_CHECKIN'])->default('DESTINATION_LANDMARK');
            $table->foreignUuid('terminal_id')->nullable()->constrained('terminals');
            $table->string('landmark_name', 150);
            $table->geography('destination_location', subtype: 'point', srid: 4326);
            $table->string('qr_hash', 64)->unique();
            $table->decimal('fixed_fare', 8, 2)->nullable();
            $table->customSoftDeletes();
            $table->timestamps();

            $table->spatialIndex('destination_location');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('destination_qr_codes');
        Schema::dropIfExists('peak_hour_schedules');
        Schema::dropIfExists('fare_rules');
        Schema::dropIfExists('queue_logs');
        Schema::dropIfExists('terminal_queues');
        Schema::dropIfExists('passenger_profiles');
    }
};
