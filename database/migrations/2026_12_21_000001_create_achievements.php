<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 42, achievements.
 *  - achievements: the badges, what a passenger or driver must do, and the reward.
 *  - user_achievements: one row per person and badge (the unique key), so a badge and its reward
 *    are given once. The reward is copied here when earned: a later edit does not change it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('achievements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 40)->nullable()->unique();
            $table->enum('audience', ['PASSENGER', 'DRIVER']);
            $table->string('name', 60);
            $table->string('icon', 20)->default('star');
            $table->enum('criterion', ['RIDES', 'WEEKS_IN_A_ROW', 'ERRANDS', 'FRIENDS', 'RATING', 'CLEAN_MONTHS']);
            $table->unsignedInteger('target');
            $table->decimal('min_rating', 3, 2)->nullable();
            $table->enum('reward_type', ['NONE', 'POINTS', 'VOUCHER', 'WALLET'])->default('NONE');
            $table->unsignedInteger('reward_amount')->default(0);
            $table->string('town', 100)->nullable();
            $table->boolean('is_active')->default(true);
            // Rewards are paid only for badges reached after this (set when a badge is added or its goal changes).
            $table->dateTime('rewards_from')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(100);
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['audience', 'is_active']);
        });

        Schema::create('user_achievements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users');
            $table->foreignUuid('achievement_id')->constrained('achievements');
            $table->unsignedInteger('progress')->default(0);
            $table->dateTime('earned_at')->nullable();
            $table->boolean('from_past_rides')->default(false);
            $table->enum('reward_type', ['NONE', 'POINTS', 'VOUCHER', 'WALLET'])->default('NONE');
            $table->unsignedInteger('reward_amount')->default(0);
            // PENDING: the month's budget was used up; paid when there is budget again.
            $table->enum('reward_status', ['NONE', 'PENDING', 'PAID'])->default('NONE');
            $table->dateTime('reward_paid_at')->nullable();
            $table->foreignUuid('toda_id')->nullable()->constrained('todas');
            $table->dateTime('seen_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'achievement_id']);
            $table->index(['achievement_id', 'earned_at']);
            $table->index(['reward_status', 'reward_type', 'reward_paid_at'], 'user_achievements_reward_index');
        });

        DB::statement("ALTER TABLE passenger_vouchers MODIFY source ENUM('REFERRAL','PROMO','ACHIEVEMENT') NOT NULL");
        DB::statement("ALTER TABLE reward_point_entries MODIFY reason ENUM('EARN','REDEEM','REFUND','ADJUST','EXPIRE','ACHIEVEMENT') NOT NULL");
    }

    public function down(): void
    {
        DB::table('reward_point_entries')->where('reason', 'ACHIEVEMENT')->update(['reason' => 'ADJUST']);
        DB::statement("ALTER TABLE reward_point_entries MODIFY reason ENUM('EARN','REDEEM','REFUND','ADJUST','EXPIRE') NOT NULL");
        DB::table('passenger_vouchers')->where('source', 'ACHIEVEMENT')->update(['source' => 'PROMO']);
        DB::statement("ALTER TABLE passenger_vouchers MODIFY source ENUM('REFERRAL','PROMO') NOT NULL");
        Schema::dropIfExists('user_achievements');
        Schema::dropIfExists('achievements');
    }
};
