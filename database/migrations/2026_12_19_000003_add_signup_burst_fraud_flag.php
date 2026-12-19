<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** VULN-008: the fraud scan flags many sign-ups from one IP address. */
return new class extends Migration
{
    private const BEFORE = ['SHARED_DEVICE', 'FREQUENT_PAIR', 'FAKE_GPS', 'HIGH_RISK_BOOKINGS', 'PAYMENT_MISMATCH', 'REFERRAL_BURST'];

    public function up(): void
    {
        Schema::table('fraud_flags', function (Blueprint $table) {
            $table->enum('type', [...self::BEFORE, 'SIGNUP_BURST'])->change();
        });
    }

    public function down(): void
    {
        Schema::table('fraud_flags', fn (Blueprint $table) => $table->enum('type', self::BEFORE)->change());
    }
};
