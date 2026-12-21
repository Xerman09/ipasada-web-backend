<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 45.6: a fare refund goes to Pitaka at once, or back to the GCash / Maya account it came
 * from (refund_to). The Pitaka entry it made is kept with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('money_adjustments', function (Blueprint $table) {
            $table->enum('refund_to', ['SOURCE', 'PITAKA'])->nullable()->after('payment_id');
            $table->foreignUuid('pitaka_entry_id')->nullable()->after('refund_to')->constrained('passenger_wallet_entries');
        });
    }

    public function down(): void
    {
        Schema::table('money_adjustments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pitaka_entry_id');
            $table->dropColumn('refund_to');
        });
    }
};
