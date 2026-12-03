<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 25: the town's own view. An LGU account reads every TODA in one municipality (no
 * changes). Admins record the town's fare ordinance (TODA fares may not go above it) and the
 * roads or areas where tricycles may not pick up or drop off.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE users MODIFY role ENUM('SUPER_ADMIN','ADMIN','TODA_PRESIDENT','DRIVER','PASSENGER','LGU') NOT NULL");
        Schema::table('users', function (Blueprint $table) {
            $table->string('lgu_municipality', 100)->nullable()->after('staff_role');
        });

        Schema::create('fare_ordinances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('lgu_municipality', 100);
            $table->string('ordinance_number', 60);
            $table->enum('trip_type', ['IRIDE', 'WERIDE']);
            $table->decimal('base_fare', 8, 2);
            $table->integer('base_distance_meters');
            $table->decimal('per_km_rate', 8, 2);
            $table->decimal('night_differential_fee', 8, 2)->default(0);
            $table->decimal('max_peak_multiplier', 3, 2)->default(1.00); // 1.00 = no peak pricing allowed
            $table->date('effective_from');
            $table->string('notes', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index(['lgu_municipality', 'trip_type', 'effective_from']);
        });

        Schema::create('road_restrictions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('lgu_municipality', 100);
            $table->string('name', 150);
            $table->string('reason', 500)->nullable();
            $table->string('ordinance_number', 60)->nullable();
            $table->geography('area', subtype: 'polygon', srid: 4326);
            $table->dateTime('starts_at')->nullable(); // null = in force now
            $table->dateTime('ends_at')->nullable();   // null = until removed
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->customSoftDeletes();
            $table->timestamps();

            $table->spatialIndex('area');
            $table->index(['lgu_municipality', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('road_restrictions');
        Schema::dropIfExists('fare_ordinances');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('lgu_municipality'));
        DB::statement("UPDATE users SET role = 'PASSENGER', is_active = 0 WHERE role = 'LGU'");
        DB::statement("ALTER TABLE users MODIFY role ENUM('SUPER_ADMIN','ADMIN','TODA_PRESIDENT','DRIVER','PASSENGER') NOT NULL");
    }
};
