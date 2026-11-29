<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Senior citizen, PWD and student fare discounts: the passenger sends a photo of their ID,
 * an admin checks it in the portal, and the 20% discount applies once approved (until the
 * ID's expiry, when it has one). Only the last 4 characters of the ID number are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discount_applications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users');
            $table->enum('discount_type', ['SENIOR', 'PWD', 'STUDENT']);
            $table->string('id_number_last4', 4);
            $table->date('id_expires_on')->nullable();
            $table->string('file_path', 512);
            $table->enum('status', ['PENDING', 'APPROVED', 'REJECTED'])->default('PENDING')->index();
            $table->string('rejection_reason', 500)->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::table('passenger_profiles', function (Blueprint $table) {
            $table->date('discount_expires_on')->nullable()->after('discount_id_verified');
        });
    }

    public function down(): void
    {
        Schema::table('passenger_profiles', fn (Blueprint $table) => $table->dropColumn('discount_expires_on'));
        Schema::dropIfExists('discount_applications');
    }
};
