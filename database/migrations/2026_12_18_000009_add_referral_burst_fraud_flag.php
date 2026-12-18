<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 38.6: the fraud scan flags a referral code with many sign-ups in a short time. */
return new class extends Migration
{
    private const BEFORE = ['SHARED_DEVICE', 'FREQUENT_PAIR', 'FAKE_GPS', 'HIGH_RISK_BOOKINGS', 'PAYMENT_MISMATCH'];

    public function up(): void
    {
        Schema::table('fraud_flags', function (Blueprint $table) {
            $table->enum('type', [...self::BEFORE, 'REFERRAL_BURST'])->change();
        });
    }

    public function down(): void
    {
        Schema::table('fraud_flags', fn (Blueprint $table) => $table->enum('type', self::BEFORE)->change());
    }
};
