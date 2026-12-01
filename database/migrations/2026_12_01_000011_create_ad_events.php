<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What passengers did with ads (Phase 13): an ad seen (at least half on screen for one second),
 * a tap on its button, or "hide for today". The app sends them in small batches; client_event_id
 * stops a retried batch from counting twice. Used for the daily cap and hides now, and for ad
 * analytics in Phase 14. When an account is erased its events are kept without the user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('ad_campaign_id')->constrained('ad_campaigns')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('type', ['VIEW', 'TAP', 'HIDE']);
            $table->string('placement', 20);
            $table->foreignUuid('toda_id')->nullable()->constrained('todas')->nullOnDelete();
            $table->string('town', 100)->nullable();
            $table->string('client_event_id', 64);
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();

            $table->unique(['user_id', 'client_event_id']);
            $table->index(['user_id', 'occurred_at']);
            $table->index(['ad_campaign_id', 'type', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_events');
    }
};
