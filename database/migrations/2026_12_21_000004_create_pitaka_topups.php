<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 45.4: Pitaka top-ups by GCash or Maya. A top-up is PENDING until the gateway confirms it,
 * and is credited once. The fraud scan gets a Pitaka flag (over the limit, or unusual use).
 */
return new class extends Migration
{
    private const FLAGS = ['SHARED_DEVICE', 'FREQUENT_PAIR', 'FAKE_GPS', 'HIGH_RISK_BOOKINGS', 'PAYMENT_MISMATCH', 'REFERRAL_BURST', 'SIGNUP_BURST'];

    public function up(): void
    {
        Schema::create('pitaka_topups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('passenger_id')->constrained('users');
            $table->decimal('amount', 10, 2);
            $table->enum('method', ['GCASH', 'MAYA']);
            $table->enum('status', ['PENDING', 'PAID', 'FAILED'])->default('PENDING');
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();
            $table->index(['passenger_id', 'status', 'created_at']);
        });

        Schema::table('fraud_flags', function (Blueprint $table) {
            $table->enum('type', [...self::FLAGS, 'PITAKA'])->change();
        });
    }

    public function down(): void
    {
        Schema::table('fraud_flags', fn (Blueprint $table) => $table->enum('type', self::FLAGS)->change());
        Schema::dropIfExists('pitaka_topups');
    }
};
