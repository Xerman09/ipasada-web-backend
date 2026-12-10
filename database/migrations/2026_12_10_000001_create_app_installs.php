<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 32.6: which app version each phone runs, to know when an old version can be forced off.
 * One row per phone and app. A phone is a hash of its device ID, never linked to an account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_installs', function (Blueprint $table) {
            $table->id();
            $table->char('device_hash', 64);
            $table->string('app', 10);
            $table->string('version', 20);
            $table->timestamp('last_seen_at');

            $table->unique(['device_hash', 'app']);
            $table->index(['app', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_installs');
    }
};
