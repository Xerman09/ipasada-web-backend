<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 45.5: rides can be paid with Pitaka, and passengers can make it their usual way to pay. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->enum('payment_method', ['CASH', 'GCASH', 'MAYA', 'WALLET_CREDIT', 'PITAKA'])->change();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->enum('default_payment_method', ['CASH', 'GCASH', 'MAYA', 'PITAKA'])->default('CASH')->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('default_payment_method', ['CASH', 'GCASH', 'MAYA'])->default('CASH')->change();
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->enum('payment_method', ['CASH', 'GCASH', 'MAYA', 'WALLET_CREDIT'])->change();
        });
    }
};
