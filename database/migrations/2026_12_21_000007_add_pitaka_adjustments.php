<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 45.9: admins can add to or take from a passenger's Pitaka, with a reason and the same approvals. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE money_adjustments MODIFY kind ENUM('WALLET_CREDIT','WALLET_DEBIT','PASSENGER_REFUND','ITEM_REFUND','PITAKA_CREDIT','PITAKA_DEBIT') NOT NULL");
        Schema::table('money_adjustments', function (Blueprint $table) {
            $table->foreignUuid('passenger_id')->nullable()->after('driver_id')->constrained('users');
        });
    }

    public function down(): void
    {
        Schema::table('money_adjustments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('passenger_id');
        });
        DB::statement("ALTER TABLE money_adjustments MODIFY kind ENUM('WALLET_CREDIT','WALLET_DEBIT','PASSENGER_REFUND','ITEM_REFUND') NOT NULL");
    }
};
