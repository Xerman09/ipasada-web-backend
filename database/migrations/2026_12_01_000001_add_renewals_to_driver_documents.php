<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Renewed papers from working drivers (rider app → Renew a paper). A renewal counts only once
 * an admin checks it; a rejected one keeps the reason so the driver can see it.
 * compliance_hold marks a driver the nightly expiry check put on hold, so approving the
 * renewal can lift that hold, and never one an admin set for another reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driver_documents', function (Blueprint $table) {
            $table->boolean('is_renewal')->default(false)->after('is_verified');
            $table->string('rejection_reason', 500)->nullable()->after('verified_by');
            $table->timestamp('reviewed_at')->nullable()->after('rejection_reason');
            $table->index(['is_renewal', 'is_verified']);
        });

        Schema::table('driver_profiles', function (Blueprint $table) {
            $table->boolean('compliance_hold')->default(false)->after('verification_status');
        });
    }

    public function down(): void
    {
        Schema::table('driver_profiles', fn (Blueprint $table) => $table->dropColumn('compliance_hold'));
        Schema::table('driver_documents', function (Blueprint $table) {
            $table->dropIndex(['is_renewal', 'is_verified']);
            $table->dropColumn(['is_renewal', 'rejection_reason', 'reviewed_at']);
        });
    }
};
