<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI document check of a TODA application: a risk rating and findings that help the admin
 * spot edited or mismatched papers. It never approves or rejects on its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('toda_applications', function (Blueprint $table) {
            // PENDING (queued or running), DONE, FAILED, SKIPPED (AI check is turned off)
            $table->string('ai_check_status', 10)->nullable()->after('rejection_reason');
            $table->enum('ai_risk', ['LOW', 'MEDIUM', 'HIGH'])->nullable()->after('ai_check_status');
            $table->json('ai_findings')->nullable()->after('ai_risk');
            $table->string('ai_model', 60)->nullable()->after('ai_findings');
            $table->string('ai_error', 300)->nullable()->after('ai_model');
            // The queued check goes through the Message Batches API (half price); this is its id.
            $table->string('ai_batch_id', 100)->nullable()->after('ai_error');
            // Tokens billed for the last check, to keep an eye on spend.
            $table->unsignedInteger('ai_input_tokens')->nullable()->after('ai_batch_id');
            $table->unsignedInteger('ai_output_tokens')->nullable()->after('ai_input_tokens');
            $table->timestamp('ai_checked_at')->nullable()->after('ai_output_tokens');
        });
    }

    public function down(): void
    {
        Schema::table('toda_applications', fn (Blueprint $table) => $table->dropColumn([
            'ai_check_status', 'ai_risk', 'ai_findings', 'ai_model', 'ai_error',
            'ai_batch_id', 'ai_input_tokens', 'ai_output_tokens', 'ai_checked_at',
        ]));
    }
};
