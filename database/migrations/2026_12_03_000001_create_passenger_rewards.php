<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 23, passenger rewards and referrals.
 *  - reward_point_entries: points earned per completed ride and spent on fares (a ledger; the
 *    balance is the sum).
 *  - promo_codes: codes iPasada gives out; a passenger claims one into a voucher.
 *  - passenger_vouchers: ₱ or % off one ride, from a promo code or a referral.
 *  - referrals: who invited whom; both get a voucher after the friend's first completed ride.
 *  - bookings: the reward used on the ride. iPasada pays it to the driver's wallet when the
 *    ride is completed, so the driver never loses the discount.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('referral_code', 10)->nullable()->unique()->after('phone_number');
        });

        Schema::create('reward_point_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('passenger_id')->constrained('users');
            $table->integer('points');
            $table->enum('reason', ['EARN', 'REDEEM', 'REFUND', 'ADJUST']);
            $table->foreignUuid('booking_id')->nullable()->constrained('bookings');
            $table->string('note', 120)->nullable();
            $table->timestamps();
            $table->index(['passenger_id', 'created_at']);
        });

        Schema::create('promo_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 20)->unique();
            $table->string('description', 120);
            $table->decimal('amount_off', 8, 2)->nullable();
            $table->unsignedTinyInteger('percent_off')->nullable();
            $table->decimal('max_off', 8, 2)->nullable();
            $table->decimal('min_fare', 8, 2)->nullable();
            $table->foreignUuid('toda_id')->nullable()->constrained('todas');
            $table->boolean('new_riders_only')->default(false);
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('uses_count')->default(0);
            $table->unsignedSmallInteger('valid_days')->default(30);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('passenger_vouchers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('passenger_id')->constrained('users');
            $table->enum('source', ['REFERRAL', 'PROMO']);
            $table->foreignUuid('promo_code_id')->nullable()->constrained('promo_codes');
            $table->string('label', 80);
            $table->decimal('amount_off', 8, 2)->nullable();
            $table->unsignedTinyInteger('percent_off')->nullable();
            $table->decimal('max_off', 8, 2)->nullable();
            $table->decimal('min_fare', 8, 2)->nullable();
            $table->foreignUuid('toda_id')->nullable()->constrained('todas');
            $table->dateTime('expires_at');
            $table->enum('status', ['AVAILABLE', 'RESERVED', 'USED'])->default('AVAILABLE');
            $table->char('booking_id', 36)->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->unique(['passenger_id', 'promo_code_id']);
            $table->index(['passenger_id', 'status']);
        });

        Schema::create('referrals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('referrer_id')->constrained('users');
            $table->foreignUuid('referred_id')->unique()->constrained('users');
            $table->enum('status', ['PENDING', 'REWARDED', 'CAPPED']);
            $table->char('booking_id', 36)->nullable();
            $table->timestamp('rewarded_at')->nullable();
            $table->timestamps();
            $table->index(['referrer_id', 'status']);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->decimal('reward_discount', 8, 2)->default(0)->after('discount_amount_applied');
            $table->unsignedInteger('reward_points')->default(0)->after('reward_discount');
            $table->char('voucher_id', 36)->nullable()->after('reward_points');
        });

        DB::statement("ALTER TABLE wallet_transactions MODIFY type ENUM('TOP_UP','COMMISSION_DEDUCTION','TRIP_PAYOUT','PENALTY_FEE','REFUND','ADJUSTMENT','INCENTIVE','REWARD_CREDIT') NOT NULL");
    }

    public function down(): void
    {
        DB::table('wallet_transactions')->where('type', 'REWARD_CREDIT')->update(['type' => 'ADJUSTMENT']);
        DB::statement("ALTER TABLE wallet_transactions MODIFY type ENUM('TOP_UP','COMMISSION_DEDUCTION','TRIP_PAYOUT','PENALTY_FEE','REFUND','ADJUSTMENT','INCENTIVE') NOT NULL");
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn(['reward_discount', 'reward_points', 'voucher_id']));
        Schema::dropIfExists('referrals');
        Schema::dropIfExists('passenger_vouchers');
        Schema::dropIfExists('promo_codes');
        Schema::dropIfExists('reward_point_entries');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('referral_code'));
    }
};
