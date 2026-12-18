<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 38.5: reward points expire after REWARD_POINTS_EXPIRY_MONTHS, oldest first. An expiry is a
 * negative EXPIRE entry in the ledger, so the balance stays the sum of all entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE reward_point_entries MODIFY reason ENUM('EARN','REDEEM','REFUND','ADJUST','EXPIRE') NOT NULL");
    }

    public function down(): void
    {
        DB::table('reward_point_entries')->where('reason', 'EXPIRE')->delete();
        DB::statement("ALTER TABLE reward_point_entries MODIFY reason ENUM('EARN','REDEEM','REFUND','ADJUST') NOT NULL");
    }
};
