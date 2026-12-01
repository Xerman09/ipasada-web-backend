<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advertising (Phase 12). Advertisers are outside businesses; each ad campaign belongs to one and
 * holds the ad's content, where it shows in the passenger app (placements), who sees it (all
 * passengers, or chosen TODAs or towns), when (dates and optional hours), a cap per passenger per
 * day and a priority. A campaign goes DRAFT -> PENDING -> APPROVED (by a second admin) or
 * REJECTED; an approved one can be PAUSED or ENDED. Any change to an approved campaign sends it
 * back to DRAFT so the new version is approved again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advertisers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('business_name', 120);
            $table->string('contact_person', 120)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->customSoftDeletes();
            $table->timestamps();
        });

        Schema::create('ad_campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('advertiser_id')->constrained('advertisers');
            $table->string('name', 120);
            $table->string('title', 60);
            $table->string('body', 140)->nullable();
            $table->string('image_path')->nullable();
            $table->enum('cta_type', ['NONE', 'LINK', 'CALL'])->default('NONE');
            $table->string('cta_value', 500)->nullable();
            $table->json('placements');
            $table->json('toda_ids')->nullable();
            $table->json('towns')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->time('daily_start_time')->nullable();
            $table->time('daily_end_time')->nullable();
            $table->unsignedTinyInteger('daily_cap')->default(3);
            $table->unsignedTinyInteger('priority')->default(2);
            $table->enum('status', ['DRAFT', 'PENDING', 'APPROVED', 'REJECTED', 'PAUSED', 'ENDED'])->default('DRAFT');
            $table->foreignUuid('submitted_by')->nullable()->constrained('users');
            $table->timestamp('submitted_at')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamp('first_approved_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index(['status', 'starts_on', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_campaigns');
        Schema::dropIfExists('advertisers');
    }
};
