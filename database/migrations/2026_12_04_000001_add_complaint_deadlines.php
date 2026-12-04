<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 26: every support request gets an owner (the TODA or iPasada) and a deadline, with
 * reminders and escalation when it is late. Each step is recorded so the passenger can follow
 * it, and the passenger rates how it was handled. Repeated complaints about one driver open a
 * conduct review.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->enum('owner', ['IPASADA', 'TODA'])->default('IPASADA')->after('status');
            $table->foreignUuid('toda_id')->nullable()->after('owner')->constrained('todas');
            $table->foreignUuid('driver_id')->nullable()->after('toda_id')->constrained('users'); // the driver it is about
            $table->timestamp('due_at')->nullable()->after('driver_id');
            $table->timestamp('reminded_at')->nullable()->after('due_at');
            $table->timestamp('escalated_at')->nullable()->after('reminded_at');
            $table->unsignedTinyInteger('rating')->nullable()->after('resolved_at');
            $table->string('rating_comment', 500)->nullable()->after('rating');
            $table->timestamp('rated_at')->nullable()->after('rating_comment');

            $table->index(['status', 'due_at']);
            $table->index(['owner', 'toda_id', 'status']);
            $table->index(['driver_id', 'created_at']);
        });

        Schema::create('support_ticket_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('support_ticket_id')->constrained('support_tickets');
            $table->string('kind', 20);          // CREATED, ASSIGNED, REPLY, RESOLVED, REASSIGNED, REMINDER, ESCALATED, LATE, RATED
            $table->string('actor_role', 12);    // PASSENGER, DRIVER, TODA, IPASADA, SYSTEM
            $table->foreignUuid('actor_id')->nullable()->constrained('users');
            $table->string('note', 500)->nullable();
            $table->boolean('is_public')->default(true); // shown to the person who asked
            $table->timestamps();

            $table->index(['support_ticket_id', 'created_at']);
        });

        Schema::create('conduct_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('driver_id')->constrained('users');
            $table->foreignUuid('toda_id')->nullable()->constrained('todas');
            $table->string('reason', 500);
            $table->json('ticket_ids');
            $table->enum('status', ['OPEN', 'CLOSED'])->default('OPEN');
            $table->string('outcome', 500)->nullable();
            $table->foreignUuid('closed_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['driver_id', 'status']);
            $table->index(['status', 'toda_id']);
        });

        // Requests already waiting get the standard 48 hours from when they were sent.
        DB::table('support_tickets')->where('status', '!=', 'RESOLVED')->whereNull('due_at')
            ->update(['due_at' => DB::raw('DATE_ADD(created_at, INTERVAL 48 HOUR)')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('conduct_reviews');
        Schema::dropIfExists('support_ticket_events');
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->dropIndex(['status', 'due_at']);
            $table->dropIndex(['owner', 'toda_id', 'status']);
            $table->dropConstrainedForeignId('toda_id');
            $table->dropConstrainedForeignId('driver_id');
            $table->dropIndex(['driver_id', 'created_at']);
            $table->dropColumn(['owner', 'due_at', 'reminded_at', 'escalated_at', 'rating', 'rating_comment', 'rated_at']);
        });
    }
};
