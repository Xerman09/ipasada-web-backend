<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 44: seasonal looks for the apps, with their dates, towns, colors and greeting. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_seasons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 40)->nullable()->unique();
            $table->string('name', 60);
            // Which pictures the apps use (AppSeason::LOOKS). An app too old to know one shows colors only.
            $table->string('look', 20);
            // First and last day, Philippine time. A repeating season uses only the month and day.
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('repeats_yearly')->default(false);
            $table->json('towns')->nullable();
            $table->string('greeting', 60);
            $table->string('greeting_fil', 60)->nullable();
            $table->string('message', 140)->nullable();
            $table->string('message_fil', 140)->nullable();
            $table->char('banner_color', 7);
            $table->char('text_color', 7);
            $table->char('accent_light', 7);
            $table->char('accent_dark', 7);
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_seasons');
    }
};
