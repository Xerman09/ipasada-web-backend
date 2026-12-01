<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Announcements from admins (or a TODA president to their own drivers): an in-app banner for the
 * chosen audience between starts_at and ends_at, plus an optional push notification sent once it
 * starts. Promos go only to passengers who turned promos on. Each person can dismiss a banner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title', 80);
            $table->string('body', 600);
            $table->enum('audience', ['EVERYONE', 'DRIVERS', 'PASSENGERS']);
            $table->foreignUuid('toda_id')->nullable()->constrained('todas');
            $table->enum('kind', ['INFO', 'PROMO'])->default('INFO');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->boolean('send_push')->default(false);
            $table->timestamp('pushed_at')->nullable();
            $table->unsignedInteger('push_count')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index(['starts_at', 'ends_at']);
        });

        Schema::create('announcement_dismissals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('announcement_id')->constrained('announcements')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['announcement_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_dismissals');
        Schema::dropIfExists('announcements');
    }
};
