<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money controls.
 *  - fare_change_requests: a TODA president's fare change (or a new peak-hour window) waits for
 *    an admin. Approved and rejected requests stay as the TODA's fare history.
 *  - money_adjustments: manual driver-wallet credits/debits and passenger refunds. Each has a
 *    reason; at or above MONEY_APPROVAL_THRESHOLD (system configuration, seeded by
 *    SystemConfigurationSeeder; ₱500 when missing) a second admin must approve it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fare_change_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('toda_id')->constrained('todas');
            $table->enum('kind', ['FARE_RULES', 'PEAK_WINDOW']);
            $table->json('proposed');
            $table->json('previous')->nullable();
            $table->string('note', 500)->nullable();
            $table->enum('status', ['PENDING', 'APPROVED', 'REJECTED', 'WITHDRAWN'])->default('PENDING');
            $table->foreignUuid('requested_by')->constrained('users');
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();

            $table->index(['toda_id', 'status', 'created_at']);
        });

        Schema::create('money_adjustments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->enum('kind', ['WALLET_CREDIT', 'WALLET_DEBIT', 'PASSENGER_REFUND']);
            $table->decimal('amount', 10, 2);
            $table->foreignUuid('driver_id')->nullable()->constrained('users');
            $table->foreignUuid('payment_id')->nullable()->constrained('payments');
            $table->string('reason', 500);
            $table->string('reference', 120)->nullable();
            $table->enum('status', ['PENDING', 'APPLIED', 'REJECTED'])->default('PENDING');
            $table->foreignUuid('requested_by')->constrained('users');
            $table->foreignUuid('approved_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->foreignUuid('wallet_transaction_id')->nullable()->constrained('wallet_transactions');
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        DB::statement("ALTER TABLE wallet_transactions MODIFY type ENUM('TOP_UP','COMMISSION_DEDUCTION','TRIP_PAYOUT','PENALTY_FEE','REFUND','ADJUSTMENT') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE wallet_transactions MODIFY type ENUM('TOP_UP','COMMISSION_DEDUCTION','TRIP_PAYOUT','PENALTY_FEE','REFUND') NOT NULL");
        Schema::dropIfExists('money_adjustments');
        Schema::dropIfExists('fare_change_requests');
    }
};
