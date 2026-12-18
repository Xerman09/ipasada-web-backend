<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 38.2: a passenger asks for a pabili's item cost back (wrong, missing, damaged or not
 * delivered). An admin decides with the photos; an approved refund is an ITEM_REFUND money
 * adjustment, taken from the driver's wallet when the driver was at fault.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('errand_refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('errand_id')->unique()->constrained('errands');
            $table->foreignUuid('booking_id')->constrained('bookings');
            $table->foreignUuid('passenger_id')->constrained('users');
            $table->string('reason', 30);
            $table->string('note', 500);
            $table->decimal('amount', 10, 2);
            // PENDING: waiting for an admin. APPROVED: waiting for a second admin. REFUNDED. DECLINED.
            $table->enum('status', ['PENDING', 'APPROVED', 'REFUNDED', 'DECLINED'])->default('PENDING');
            $table->boolean('charge_driver')->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        DB::statement("ALTER TABLE money_adjustments MODIFY kind ENUM('WALLET_CREDIT','WALLET_DEBIT','PASSENGER_REFUND','ITEM_REFUND') NOT NULL");
        Schema::table('money_adjustments', function (Blueprint $table) {
            $table->foreignUuid('errand_refund_id')->nullable()->after('payment_id')->constrained('errand_refunds');
        });
    }

    public function down(): void
    {
        Schema::table('money_adjustments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('errand_refund_id');
        });
        DB::statement("ALTER TABLE money_adjustments MODIFY kind ENUM('WALLET_CREDIT','WALLET_DEBIT','PASSENGER_REFUND') NOT NULL");
        Schema::dropIfExists('errand_refunds');
    }
};
