<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 45.2, Pitaka: the passenger wallet, kept apart from the driver credit wallet.
 *  - passenger_wallets: one per passenger. `held` is the part set aside for rides not yet
 *    finished. The database itself refuses a balance below zero or more held than there is.
 *  - passenger_wallet_entries: every peso in or out. Never edited or deleted (the model refuses);
 *    a mistake is fixed with a new entry. external_reference makes a top-up or refund count once.
 *  - passenger_wallet_holds: one per booking paid with Pitaka (the unique key), so a fare is
 *    held, taken or released once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passenger_wallets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('passenger_id')->unique()->constrained('users');
            $table->decimal('balance', 10, 2)->default(0);
            $table->decimal('held', 10, 2)->default(0);
            $table->boolean('is_frozen')->default(false);
            $table->string('frozen_reason', 255)->nullable();
            $table->dateTime('frozen_at')->nullable();
            $table->foreignUuid('frozen_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('passenger_wallet_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('wallet_id')->constrained('passenger_wallets');
            $table->decimal('amount', 10, 2);              // + money in, - money out
            $table->decimal('balance_after', 10, 2);
            $table->enum('type', ['TOP_UP', 'RIDE_FARE', 'REFUND', 'CREDIT', 'DEBIT', 'FORFEIT']);
            $table->nullableUuidMorphs('reference');
            $table->string('external_reference', 191)->nullable()->unique();
            $table->string('description', 255);
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['wallet_id', 'created_at']);
            $table->index(['type', 'created_at']);
        });

        Schema::create('passenger_wallet_holds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('wallet_id')->constrained('passenger_wallets');
            $table->foreignUuid('booking_id')->unique()->constrained('bookings');
            $table->decimal('amount', 10, 2);
            $table->enum('status', ['HELD', 'CAPTURED', 'RELEASED'])->default('HELD');
            $table->decimal('captured_amount', 10, 2)->nullable();
            $table->foreignUuid('entry_id')->nullable()->constrained('passenger_wallet_entries');
            $table->timestamps();
            $table->index(['wallet_id', 'status']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE passenger_wallets ADD CONSTRAINT passenger_wallets_balance_ok CHECK (balance >= 0 AND held >= 0 AND held <= balance)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('passenger_wallet_holds');
        Schema::dropIfExists('passenger_wallet_entries');
        Schema::dropIfExists('passenger_wallets');
    }
};
