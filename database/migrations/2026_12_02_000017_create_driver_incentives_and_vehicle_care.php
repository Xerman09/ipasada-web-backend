<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 22, driver earnings and incentives.
 *  - driver_incentives: goals ("20 passengers today"), streaks (hit the daily goal N days in a row)
 *    and boosts (extra per passenger during peak hours or a rainy afternoon), set by iPasada for
 *    everyone or one TODA, or by a TODA for its own drivers.
 *  - incentive_awards: each bonus a driver earned. iPasada pays into the wallet; a TODA pays in
 *    cash and marks it paid in the portal.
 *  - vehicle_care_items and fuel_logs: the driver's own maintenance reminders and fuel log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_incentives', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('toda_id')->nullable()->constrained('todas');
            $table->enum('funded_by', ['IPASADA', 'TODA']);
            $table->enum('kind', ['GOAL', 'STREAK', 'BOOST']);
            $table->string('name', 80);
            $table->enum('period', ['DAY', 'WEEK'])->nullable();
            $table->unsignedSmallInteger('target_rides')->nullable();
            $table->unsignedTinyInteger('streak_days')->nullable();
            $table->decimal('amount', 8, 2);
            $table->string('boost_days', 20)->nullable();
            $table->time('boost_from')->nullable();
            $table->time('boost_to')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['is_active', 'kind']);
        });

        Schema::create('incentive_awards', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('incentive_id')->constrained('driver_incentives');
            $table->foreignUuid('driver_id')->constrained('users');
            $table->foreignUuid('toda_id')->nullable()->constrained('todas');
            $table->string('period_key', 48);
            $table->decimal('amount', 8, 2);
            $table->enum('funded_by', ['IPASADA', 'TODA']);
            $table->foreignUuid('booking_id')->nullable()->constrained('bookings');
            $table->char('wallet_transaction_id', 36)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignUuid('paid_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['incentive_id', 'driver_id', 'period_key']);
            $table->index(['driver_id', 'created_at']);
        });

        Schema::create('vehicle_care_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('driver_id')->constrained('users');
            $table->enum('kind', ['OIL_CHANGE', 'BRAKES', 'TIRES', 'REGISTRATION', 'OTHER']);
            $table->string('label', 60)->nullable();
            $table->unsignedSmallInteger('every_days')->nullable();
            $table->unsignedInteger('every_km')->nullable();
            $table->date('last_done_on')->nullable();
            $table->unsignedInteger('last_done_km')->nullable();
            $table->date('due_on')->nullable();
            $table->string('reminded_for', 20)->nullable();
            $table->timestamps();
            $table->index('driver_id');
        });

        Schema::create('fuel_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('driver_id')->constrained('users');
            $table->date('filled_on');
            $table->decimal('liters', 6, 2);
            $table->decimal('amount', 8, 2);
            $table->unsignedInteger('odometer_km')->nullable();
            $table->timestamps();
            $table->index(['driver_id', 'filled_on']);
        });

        DB::statement("ALTER TABLE wallet_transactions MODIFY type ENUM('TOP_UP','COMMISSION_DEDUCTION','TRIP_PAYOUT','PENALTY_FEE','REFUND','ADJUSTMENT','INCENTIVE') NOT NULL");
    }

    public function down(): void
    {
        DB::table('wallet_transactions')->where('type', 'INCENTIVE')->update(['type' => 'ADJUSTMENT']);
        DB::statement("ALTER TABLE wallet_transactions MODIFY type ENUM('TOP_UP','COMMISSION_DEDUCTION','TRIP_PAYOUT','PENALTY_FEE','REFUND','ADJUSTMENT') NOT NULL");
        Schema::dropIfExists('fuel_logs');
        Schema::dropIfExists('vehicle_care_items');
        Schema::dropIfExists('incentive_awards');
        Schema::dropIfExists('driver_incentives');
    }
};
