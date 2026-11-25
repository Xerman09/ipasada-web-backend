<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Convention: every *driver_id* column references users.id (the DRIVER user),
 | matching the broadcast channel rules ($user->id === $trip->driver_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('todas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 150);
            $table->string('code', 20)->unique();
            $table->string('lgu_municipality', 100);
            $table->geography('boundary_polygon', subtype: 'polygon', srid: 4326);
            $table->foreignUuid('president_user_id')->nullable()->constrained('users');
            $table->customSoftDeletes();
            $table->timestamps();

            $table->spatialIndex('boundary_polygon');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreign('toda_id')->references('id')->on('todas');
        });

        Schema::create('terminals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('toda_id')->constrained('todas');
            $table->string('name', 100);
            $table->geography('location', subtype: 'point', srid: 4326);
            $table->integer('geofence_radius_meters')->default(50);
            $table->boolean('is_active')->default(true);
            $table->customSoftDeletes();
            $table->timestamps();

            $table->spatialIndex('location');
        });

        Schema::create('driver_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users');
            $table->string('license_number', 50)->nullable();
            $table->date('license_expiration_date')->nullable();
            $table->string('driver_code', 20)->nullable()->unique();
            $table->enum('verification_status', ['DRAFT', 'SUBMITTED', 'ENDORSED_BY_TODA', 'APPROVED', 'REJECTED', 'SUSPENDED', 'EXPIRED'])->default('DRAFT');
            $table->decimal('rating_avg', 3, 2)->default(5.00);
            $table->integer('total_trips')->default(0);
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index('verification_status');
        });

        Schema::create('driver_toda_memberships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('driver_id')->constrained('users');
            $table->foreignUuid('toda_id')->constrained('todas');
            $table->string('body_number', 30);
            $table->boolean('is_active')->default(true);
            $table->timestamp('endorsed_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            // Only active, non-deleted memberships claim a body number.
            $table->string('active_body_virtual', 30)->nullable()
                ->virtualAs('IF(is_active = 1 AND is_delete = 0, body_number, NULL)');
            $table->customSoftDeletes();
            $table->timestamps();

            $table->unique(['toda_id', 'active_body_virtual'], 'unique_active_body_per_toda');
        });

        Schema::create('driver_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('driver_id')->constrained('users');
            $table->enum('document_type', ['LTO_LICENSE', 'NBI_CLEARANCE', 'MTOP_FRANCHISE', 'VEHICLE_OR', 'VEHICLE_CR', 'TODA_ENDORSEMENT', 'PRE_SHIFT_SELFIE', 'DISCOUNT_ID']);
            $table->string('file_path', 512);
            $table->date('expiration_date')->nullable();
            $table->boolean('is_verified')->default(false);
            $table->foreignUuid('verified_by')->nullable()->constrained('users');
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index(['driver_id', 'document_type']);
            $table->index('expiration_date');
        });

        Schema::create('vehicles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('driver_id')->constrained('users');
            $table->string('plate_number', 20);
            $table->string('mtop_number', 50);
            $table->date('mtop_expiration_date');
            $table->string('make_model', 50)->nullable();
            $table->string('chassis_number', 50);
            $table->string('engine_number', 50);
            $table->boolean('is_active')->default(true);
            $table->string('active_plate_virtual', 20)->nullable()
                ->virtualAs('IF(is_delete = 0, plate_number, NULL)');
            $table->customSoftDeletes();
            $table->timestamps();

            $table->unique('active_plate_virtual', 'unique_active_plate');
            $table->index('mtop_expiration_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicles');
        Schema::dropIfExists('driver_documents');
        Schema::dropIfExists('driver_toda_memberships');
        Schema::dropIfExists('driver_profiles');
        Schema::dropIfExists('terminals');
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['toda_id']);
        });
        Schema::dropIfExists('todas');
    }
};
