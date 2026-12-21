<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 45.8: fares paid to iPasada (Pitaka, GCash, Maya) reach drivers in cash once a week.
 *  - driver_payouts: one list per week. period_to is unique, so a week is listed once.
 *  - driver_payout_lines: what each driver is owed on that list. An unpaid line is CARRIED into
 *    the next list. `attempt` goes up when a payment is taken back, so each has its own reference.
 *  - driver_payout_sends: cash iPasada handed to a TODA. What a TODA still holds is its sends
 *    less the lines it paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_payouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->date('period_from');
            $table->date('period_to')->unique();
            $table->enum('status', ['DRAFT', 'APPROVED'])->default('DRAFT');
            $table->foreignUuid('approved_by')->nullable()->constrained('users');
            $table->dateTime('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('driver_payout_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('payout_id')->constrained('driver_payouts');
            $table->foreignUuid('driver_id')->constrained('users');
            $table->foreignUuid('toda_id')->nullable()->constrained('todas');
            $table->decimal('fares', 10, 2)->default(0);
            $table->decimal('carried', 10, 2)->default(0);
            $table->decimal('amount', 10, 2);
            $table->enum('status', ['READY', 'HELD', 'PAID', 'CONFIRMED', 'DISPUTED', 'CARRIED'])->default('READY');
            $table->string('hold_reason', 255)->nullable();
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->foreignUuid('paid_by')->nullable()->constrained('users');
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->string('dispute_note', 500)->nullable();
            $table->string('resolution', 500)->nullable();
            $table->timestamps();
            $table->unique(['payout_id', 'driver_id']);
            $table->index(['toda_id', 'status']);
            $table->index(['driver_id', 'status']);
        });

        Schema::create('driver_payout_sends', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('payout_id')->constrained('driver_payouts');
            $table->foreignUuid('toda_id')->constrained('todas');
            $table->decimal('amount', 10, 2);
            $table->string('reference', 120)->nullable();
            $table->foreignUuid('sent_by')->constrained('users');
            $table->timestamps();
        });

        DB::statement("ALTER TABLE wallet_transactions MODIFY type ENUM('TOP_UP','COMMISSION_DEDUCTION','TRIP_PAYOUT','PENALTY_FEE','REFUND','ADJUSTMENT','INCENTIVE','REWARD_CREDIT','CASH_PAYOUT') NOT NULL");
    }

    public function down(): void
    {
        DB::table('wallet_transactions')->where('type', 'CASH_PAYOUT')->update(['type' => 'ADJUSTMENT']);
        DB::statement("ALTER TABLE wallet_transactions MODIFY type ENUM('TOP_UP','COMMISSION_DEDUCTION','TRIP_PAYOUT','PENALTY_FEE','REFUND','ADJUSTMENT','INCENTIVE','REWARD_CREDIT') NOT NULL");
        Schema::dropIfExists('driver_payout_sends');
        Schema::dropIfExists('driver_payout_lines');
        Schema::dropIfExists('driver_payouts');
    }
};
