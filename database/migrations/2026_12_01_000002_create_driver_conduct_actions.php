<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Driver discipline record: warnings and time-limited suspensions an admin (or, for warnings,
 * the driver's TODA president) gives, each with a reason, optionally tied to a ride or support
 * request. conduct_hold marks a driver suspended for conduct, kept apart from compliance_hold
 * (an expired paper) so ending one never reactivates a driver still held by the other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_conduct_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('driver_id')->constrained('users');
            $table->enum('action', ['WARNING', 'SUSPENSION']);
            $table->enum('category', ['SAFETY', 'RUDENESS', 'OVERCHARGING', 'ROUTE', 'NO_SHOW', 'OTHER']);
            $table->text('reason');
            $table->foreignUuid('booking_id')->nullable()->constrained('bookings');
            $table->foreignUuid('support_ticket_id')->nullable()->constrained('support_tickets');
            $table->timestamp('suspended_until')->nullable();
            $table->foreignUuid('issued_by')->constrained('users');
            $table->timestamp('lifted_at')->nullable();
            $table->foreignUuid('lifted_by')->nullable()->constrained('users');
            $table->string('lift_reason', 500)->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index(['driver_id', 'created_at']);
            $table->index(['action', 'lifted_at', 'suspended_until']);
        });

        Schema::table('driver_profiles', function (Blueprint $table) {
            $table->boolean('conduct_hold')->default(false)->after('compliance_hold');
        });
    }

    public function down(): void
    {
        Schema::table('driver_profiles', fn (Blueprint $table) => $table->dropColumn('conduct_hold'));
        Schema::dropIfExists('driver_conduct_actions');
    }
};
