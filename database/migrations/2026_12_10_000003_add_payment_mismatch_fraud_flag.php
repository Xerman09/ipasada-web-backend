<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 33.6: the daily payment match raises PAYMENT_MISMATCH flags. */
return new class extends Migration
{
    private const BEFORE = ['SHARED_DEVICE', 'FREQUENT_PAIR', 'FAKE_GPS', 'HIGH_RISK_BOOKINGS'];

    public function up(): void
    {
        Schema::table('fraud_flags', function (Blueprint $table) {
            $table->enum('type', [...self::BEFORE, 'PAYMENT_MISMATCH'])->change();
        });
    }

    public function down(): void
    {
        Schema::table('fraud_flags', function (Blueprint $table) {
            $table->enum('type', self::BEFORE)->change();
        });
    }
};
