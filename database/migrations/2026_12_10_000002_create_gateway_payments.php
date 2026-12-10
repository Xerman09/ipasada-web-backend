<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 33.2: online payments through PayMongo or Xendit, and their refunds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('gateway', 20);                  // paymongo | xendit
            $table->string('purpose', 20);                  // RIDE | TOPUP | AD_INVOICE
            $table->uuidMorphs('payable');                  // Payment, WalletTopup, AdInvoice
            $table->string('method', 10);                   // GCASH | MAYA
            $table->decimal('amount', 10, 2);
            $table->decimal('refunded_amount', 10, 2)->default(0);
            $table->decimal('fee', 10, 2)->nullable();      // from the daily match (33.6)
            $table->string('status', 20)->default('PENDING'); // PENDING | PAID | FAILED | REFUNDED | EXPIRED
            $table->string('checkout_ref', 100)->nullable()->unique();
            $table->string('payment_ref', 100)->nullable()->index();
            $table->text('checkout_url')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['gateway', 'paid_at']);
        });

        Schema::create('gateway_refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('gateway_payment_id')->constrained('gateway_payments');
            $table->decimal('amount', 10, 2);
            $table->string('reason', 500);
            $table->string('refund_ref', 100)->nullable();
            $table->foreignUuid('money_adjustment_id')->nullable()->constrained('money_adjustments');
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_refunds');
        Schema::dropIfExists('gateway_payments');
    }
};
