<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 27: help a passenger needs (wheelchair, senior, a lot of baggage) on each ride and as a
 * saved default, the help a driver's tricycle can give (set by the TODA), and display settings
 * (text size, simple mode) that follow the account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('assistance_needs')->nullable()->after('default_payment_method');
            $table->string('text_size', 8)->default('NORMAL')->after('assistance_needs');
            $table->boolean('simple_mode')->default(false)->after('text_size');
        });
        Schema::table('driver_profiles', fn (Blueprint $table) => $table->json('assistance_tags')->nullable());
        foreach (['bookings', 'scheduled_rides', 'recurring_rides'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->json('assistance')->nullable()->after('has_baggage'));
        }
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['assistance_needs', 'text_size', 'simple_mode']));
        Schema::table('driver_profiles', fn (Blueprint $table) => $table->dropColumn('assistance_tags'));
        foreach (['bookings', 'scheduled_rides', 'recurring_rides'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('assistance'));
        }
    }
};
