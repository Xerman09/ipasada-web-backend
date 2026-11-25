<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trips', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('toda_id')->constrained('todas');
            $table->foreignUuid('terminal_id')->nullable()->constrained('terminals');
            $table->foreignUuid('driver_id')->constrained('users');
            $table->foreignUuid('vehicle_id')->constrained('vehicles');
            $table->enum('trip_type', ['IRIDE', 'WERIDE']);
            $table->enum('status', ['SEARCHING', 'ASSIGNED', 'DRIVER_ARRIVED', 'IN_PROGRESS', 'COMPLETED', 'CANCELLED'])->default('SEARCHING');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index(['driver_id', 'status']);
            $table->index(['toda_id', 'status']);
        });

        Schema::create('bookings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('trip_id')->nullable()->constrained('trips');
            $table->foreignUuid('passenger_id')->constrained('users');
            $table->enum('trip_type', ['IRIDE', 'WERIDE']);
            $table->geography('pickup_location', subtype: 'point', srid: 4326);
            $table->geography('dropoff_location', subtype: 'point', srid: 4326);
            $table->text('pickup_address')->nullable();
            $table->text('dropoff_address')->nullable();
            $table->string('origin_barangay', 100)->nullable();
            $table->string('origin_municipality', 100)->nullable();
            $table->string('origin_province', 100)->nullable();
            $table->decimal('pickup_distance_offset_meters', 8, 2)->nullable();
            $table->integer('origin_risk_score')->default(0);
            $table->decimal('calculated_fare', 8, 2)->nullable();
            $table->enum('discount_type', ['NONE', 'SENIOR', 'PWD', 'STUDENT'])->default('NONE');
            $table->decimal('discount_amount_applied', 8, 2)->default(0.00);
            $table->string('boarding_pin', 4);
            $table->string('share_token', 64)->unique();
            $table->enum('status', ['PENDING', 'ACCEPTED', 'BOARDED', 'COMPLETED', 'CANCELLED', 'NO_SHOW'])->default('PENDING');
            $table->customSoftDeletes();
            $table->timestamps();

            $table->spatialIndex('pickup_location');
            $table->spatialIndex('dropoff_location');
            $table->index(['passenger_id', 'status']);
            $table->index('origin_municipality');
        });

        Schema::create('dispatch_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('booking_id')->constrained('bookings');
            $table->foreignUuid('driver_id')->constrained('users');
            $table->timestamp('offered_at');
            $table->timestamp('responded_at')->nullable();
            $table->string('outcome', 50)->nullable();
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('booking_id')->constrained('bookings');
            $table->foreignUuid('passenger_id')->constrained('users');
            $table->decimal('amount', 8, 2);
            $table->enum('payment_method', ['CASH', 'GCASH', 'MAYA', 'WALLET_CREDIT']);
            $table->enum('status', ['PENDING', 'PAID', 'FAILED', 'REFUNDED'])->default('PENDING');
            $table->string('reference_number', 100)->nullable()->index();
            $table->timestamp('paid_at')->nullable();
            $table->customSoftDeletes();
            $table->timestamps();
        });

        Schema::create('commission_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('trip_id')->constrained('trips');
            $table->foreignUuid('driver_id')->constrained('users');
            $table->decimal('gross_fare', 8, 2);
            $table->decimal('commission_rate', 4, 3);
            $table->decimal('commission_amount', 8, 2);
            $table->customSoftDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_records');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('dispatch_logs');
        Schema::dropIfExists('bookings');
        Schema::dropIfExists('trips');
    }
};
