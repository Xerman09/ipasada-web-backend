<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A TODA applies to join iPasada from the public form (/toda/apply). An admin reviews it; on
 * approval the TODA and its president's portal account are created from these details.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('toda_applications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('reference', 12)->unique();
            $table->enum('status', ['PENDING', 'APPROVED', 'REJECTED'])->default('PENDING')->index();

            // The TODA
            $table->string('toda_name', 150);
            $table->string('lgu_municipality', 100);
            $table->string('area_served', 300);
            $table->unsignedSmallInteger('member_count');
            $table->string('accreditation_number', 60)->nullable();
            $table->json('boundary_points');

            // The president, who becomes the TODA_PRESIDENT portal account
            $table->string('president_name', 150);
            $table->string('phone_number', 20)->index();
            $table->string('email', 255)->nullable();
            $table->string('password', 255);

            // Private vault keys (RA 10173): served only through 5-minute links
            $table->string('accreditation_file_path', 500);
            $table->string('president_id_file_path', 500);

            $table->timestamp('consented_at');
            $table->string('ip_address', 45)->nullable();

            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->foreignUuid('toda_id')->nullable()->constrained('todas')->nullOnDelete();
            $table->foreignUuid('president_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('toda_applications');
    }
};
