<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safety and fraud.
 *  - fraud_flags: raised by the scheduled fraud scan (shared phones, driver–passenger pairs that
 *    ride together too often, faked GPS, repeated high-risk bookings). One row per signal_key;
 *    an admin dismisses it or marks it acted on. A dismissed flag only comes back when the
 *    evidence grows past what was dismissed.
 *  - lost_items: a "left something in the tricycle" report, tracked from reported to returned.
 *    toda_id is the TODA of the ride, so the president of that TODA can help.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fraud_flags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->enum('type', ['SHARED_DEVICE', 'FREQUENT_PAIR', 'FAKE_GPS', 'HIGH_RISK_BOOKINGS']);
            $table->string('signal_key', 191)->unique();
            $table->foreignUuid('user_id')->nullable()->constrained('users');
            $table->foreignUuid('related_user_id')->nullable()->constrained('users');
            $table->unsignedInteger('count');
            $table->unsignedInteger('reviewed_count')->nullable();
            $table->json('evidence');
            $table->enum('status', ['OPEN', 'DISMISSED', 'ACTIONED'])->default('OPEN');
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamp('last_seen_at');
            $table->timestamps();

            $table->index(['status', 'last_seen_at']);
        });

        Schema::create('lost_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('passenger_id')->constrained('users');
            $table->foreignUuid('booking_id')->nullable()->constrained('bookings');
            $table->foreignUuid('driver_id')->nullable()->constrained('users');
            $table->foreignUuid('toda_id')->nullable()->constrained('todas');
            $table->foreignUuid('support_ticket_id')->nullable()->constrained('support_tickets');
            $table->string('description', 500);
            $table->enum('status', ['REPORTED', 'FOUND', 'RETURNED', 'NOT_FOUND'])->default('REPORTED');
            $table->string('note', 500)->nullable();
            $table->foreignUuid('updated_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['toda_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lost_items');
        Schema::dropIfExists('fraud_flags');
    }
};
