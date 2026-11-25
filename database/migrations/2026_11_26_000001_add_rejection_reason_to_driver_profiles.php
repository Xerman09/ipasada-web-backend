<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Why the TODA or admin sent the application back, shown to the driver until they resubmit. */
    public function up(): void
    {
        Schema::table('driver_profiles', function (Blueprint $table) {
            $table->text('rejection_reason')->nullable()->after('verification_status');
            $table->timestamp('rejected_at')->nullable()->after('rejection_reason');
        });
    }

    public function down(): void
    {
        Schema::table('driver_profiles', function (Blueprint $table) {
            $table->dropColumn(['rejection_reason', 'rejected_at']);
        });
    }
};
