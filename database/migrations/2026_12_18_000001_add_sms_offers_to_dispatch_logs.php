<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 40.4: a ride offer also sent by SMS, because the driver's app had stopped reaching the
 * server. sms_code is what the driver texts back (OO 1234); sms_sent_at gives the offer the
 * longer SMS window.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispatch_logs', function (Blueprint $table) {
            $table->string('sms_code', 4)->nullable()->after('outcome');
            $table->timestamp('sms_sent_at')->nullable()->after('sms_code');
        });
    }

    public function down(): void
    {
        Schema::table('dispatch_logs', function (Blueprint $table) {
            $table->dropColumn(['sms_code', 'sms_sent_at']);
        });
    }
};
