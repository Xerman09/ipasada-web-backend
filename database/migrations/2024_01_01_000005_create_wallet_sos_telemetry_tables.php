<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_wallets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('driver_id')->unique()->constrained('users');
            $table->decimal('balance', 10, 2)->default(0.00);
            $table->boolean('is_locked')->default(false);
            $table->customSoftDeletes();
            $table->timestamps();
        });

        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('wallet_id')->constrained('driver_wallets');
            $table->decimal('amount', 10, 2);
            $table->enum('type', ['TOP_UP', 'COMMISSION_DEDUCTION', 'TRIP_PAYOUT', 'PENALTY_FEE', 'REFUND']);
            $table->char('reference_id', 36)->nullable();
            $table->text('description')->nullable();
            $table->timestamps();

            $table->index(['wallet_id', 'created_at']);
        });

        Schema::create('ratings_feedback', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('booking_id')->unique()->constrained('bookings');
            $table->foreignUuid('passenger_id')->constrained('users');
            $table->foreignUuid('driver_id')->constrained('users');
            $table->tinyInteger('rating');
            $table->text('feedback_text')->nullable();
            $table->customSoftDeletes();
            $table->timestamps();
        });

        Schema::create('user_emergency_contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users');
            $table->string('contact_name', 100);
            $table->string('contact_phone', 20);
            $table->customSoftDeletes();
            $table->timestamps();
        });

        Schema::create('sos_incidents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('trip_id')->nullable()->constrained('trips');
            $table->foreignUuid('reported_by_user_id')->constrained('users');
            $table->geography('location', subtype: 'point', srid: 4326);
            $table->enum('status', ['TRIGGERED', 'RESPONDED', 'RESOLVED', 'FALSE_ALARM'])->default('TRIGGERED');
            $table->timestamp('resolved_at')->nullable();
            $table->customSoftDeletes();
            $table->timestamps();

            $table->spatialIndex('location');
            $table->index('status');
        });

        // Granular GPS breadcrumbs: purged after 90 days (RA 10173), not soft-deleted.
        Schema::create('trip_location_tracks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('trip_id')->constrained('trips');
            $table->foreignUuid('driver_id')->constrained('users');
            $table->geography('location', subtype: 'point', srid: 4326);
            $table->decimal('speed_kmh', 5, 2)->nullable();
            $table->decimal('heading', 5, 2)->nullable();
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->spatialIndex('location');
            $table->index(['trip_id', 'recorded_at']);
            $table->index('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_location_tracks');
        Schema::dropIfExists('sos_incidents');
        Schema::dropIfExists('user_emergency_contacts');
        Schema::dropIfExists('ratings_feedback');
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('driver_wallets');
    }
};
