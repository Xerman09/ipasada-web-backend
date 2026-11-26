<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Task 6.5: GCash / Maya wallet top-ups wait in wallet_topups until the provider's
     * webhook confirms them. Wallet transactions record their source and the provider's
     * reference, which is unique so a repeated webhook cannot credit twice.
     */
    public function up(): void
    {
        Schema::create('wallet_topups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('driver_id')->constrained('users');
            $table->enum('provider', ['GCASH', 'MAYA']);
            $table->decimal('amount', 10, 2);
            $table->enum('status', ['PENDING', 'PAID', 'FAILED', 'EXPIRED'])->default('PENDING');
            $table->string('reference_number', 100)->nullable()->unique();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['driver_id', 'status']);
        });

        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->string('source', 20)->nullable()->after('type');
            $table->string('external_reference', 120)->nullable()->unique()->after('reference_id');
        });
    }

    public function down(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->dropUnique(['external_reference']);
            $table->dropColumn(['source', 'external_reference']);
        });
        Schema::dropIfExists('wallet_topups');
    }
};
