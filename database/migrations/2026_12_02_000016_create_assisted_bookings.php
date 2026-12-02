<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 21, booking without a smartphone. A booking now records how it was made (the app, a
 * walk-in at the terminal, a phoned-in hotline call, or a text message), who booked it for the
 * rider, and the rider's name and phone number for SMS updates. Terminals get a short code that
 * people text to book from there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->string('booking_channel', 12)->default('APP')->after('trip_type')->index();
            $table->foreignUuid('booked_by')->nullable()->after('booking_channel')->constrained('users');
            $table->string('contact_name', 80)->nullable()->after('booked_by');
            $table->string('contact_phone', 20)->nullable()->after('contact_name');
        });

        Schema::table('terminals', function (Blueprint $table) {
            $table->string('sms_code', 10)->nullable()->unique()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('terminals', fn (Blueprint $table) => $table->dropColumn('sms_code'));
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('booked_by');
            $table->dropColumn(['booking_channel', 'contact_name', 'contact_phone']);
        });
    }
};
