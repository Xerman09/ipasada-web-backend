<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('full_name', 150)->nullable();
            $table->string('phone_number', 20)->unique();
            $table->timestamp('phone_verified_at')->nullable();
            $table->string('email', 255)->nullable();
            $table->string('password', 255);
            $table->enum('role', ['SUPER_ADMIN', 'ADMIN', 'TODA_PRESIDENT', 'DRIVER', 'PASSENGER']);
            // TODA scoping for TODA_PRESIDENT (FK added in 000002 once `todas` exists).
            $table->uuid('toda_id')->nullable()->index();
            $table->string('device_fingerprint', 255)->nullable()->index();
            $table->text('fcm_token')->nullable();
            $table->boolean('is_active')->default(true);
            $table->rememberToken();
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index('role');
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignUuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        Schema::create('system_configurations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('key', 100)->unique();
            $table->text('value');
            $table->text('description')->nullable();
            $table->customSoftDeletes();
            $table->timestamps();
        });

        Schema::create('user_consents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users');
            $table->string('consent_type', 50);
            $table->string('policy_version', 20)->nullable();
            $table->string('ip_address', 45);
            $table->text('user_agent')->nullable();
            $table->timestamp('consented_at');
            $table->timestamps();
        });

        Schema::create('kyc_verifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users');
            $table->enum('status', ['NOT_SUBMITTED', 'PENDING', 'VERIFIED', 'REJECTED'])->default('NOT_SUBMITTED');
            $table->decimal('liveness_score', 5, 2)->nullable();
            $table->string('id_type', 50)->nullable();
            $table->string('id_number_hash', 64)->nullable()->index();
            $table->json('ocr_data')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('identity_blacklists', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('national_id_hash', 64)->nullable()->index();
            $table->string('license_number_hash', 64)->nullable()->index();
            $table->text('reason');
            $table->foreignUuid('blacklisted_by')->constrained('users');
            $table->timestamps();
        });

        Schema::create('system_activity_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->nullable()->constrained('users');
            $table->string('action', 100);
            $table->string('model_type', 100)->nullable();
            $table->char('model_id', 36)->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();

            $table->index(['model_type', 'model_id']);
            $table->index('action');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_activity_logs');
        Schema::dropIfExists('identity_blacklists');
        Schema::dropIfExists('kyc_verifications');
        Schema::dropIfExists('user_consents');
        Schema::dropIfExists('system_configurations');
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
