<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 38.1: a padala's receiver gets a 4-digit code by SMS and gives it to the driver at the
 * drop-off. Null for pabili, and for padala booked before this change (no code is asked).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('errands', function (Blueprint $table) {
            $table->string('delivery_code', 4)->nullable()->after('recipient_phone');
            $table->timestamp('delivery_code_sent_at')->nullable()->after('delivery_code');
        });
    }

    public function down(): void
    {
        Schema::table('errands', function (Blueprint $table) {
            $table->dropColumn(['delivery_code', 'delivery_code_sent_at']);
        });
    }
};
