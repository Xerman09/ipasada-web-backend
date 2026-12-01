<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Privacy compliance (RA 10173, the Data Privacy Act).
 *  - data_requests: requests from a person about their own data (a copy, a correction, erasure,
 *    or an objection), with a due date and what was done.
 *  - data_breaches: the breach record. A breach likely to cause real harm must be reported to the
 *    National Privacy Commission (and the people affected) within 72 hours of discovery; every
 *    breach goes in the yearly report.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->enum('type', ['COPY', 'CORRECTION', 'ERASURE', 'OBJECTION']);
            $table->foreignUuid('user_id')->nullable()->constrained('users');
            $table->string('requester_name', 150);
            $table->string('contact', 150);
            $table->text('details');
            $table->enum('channel', ['APP', 'EMAIL', 'PHONE', 'IN_PERSON', 'LETTER'])->default('EMAIL');
            $table->timestamp('received_at');
            $table->date('due_on');
            $table->enum('status', ['OPEN', 'DONE', 'DENIED'])->default('OPEN');
            $table->text('outcome')->nullable();
            $table->foreignUuid('recorded_by')->constrained('users');
            $table->foreignUuid('closed_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'due_on']);
        });

        Schema::create('data_breaches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title', 200);
            $table->text('description');
            $table->string('data_involved', 500);
            $table->unsignedInteger('people_affected')->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('discovered_at');
            $table->boolean('serious_harm_likely');
            $table->text('measures')->nullable();
            $table->timestamp('npc_notified_at')->nullable();
            $table->timestamp('people_notified_at')->nullable();
            $table->enum('status', ['OPEN', 'CLOSED'])->default('OPEN');
            $table->foreignUuid('recorded_by')->constrained('users');
            $table->timestamps();

            $table->index('discovered_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_breaches');
        Schema::dropIfExists('data_requests');
    }
};
