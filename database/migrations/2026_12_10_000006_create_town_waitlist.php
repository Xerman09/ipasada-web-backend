<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 35.2: passengers who asked to be told when a town that is not open yet starts. They get a
 * push and an SMS when the town is set to open, and notified_at keeps them from getting it twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('town_waitlist', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('town_id')->constrained('towns')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['town_id', 'user_id']);
            $table->index(['town_id', 'notified_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('town_waitlist');
    }
};
