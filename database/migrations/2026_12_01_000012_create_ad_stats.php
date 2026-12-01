<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ad analytics (Phase 14). Raw events (ad_events) are kept 90 days; the counts that reports use
 * are rolled up per ad per day (by spot and area) and kept as long as the campaign is.
 * - ad_events.is_counted: false for taps repeated within minutes and views past the daily cap,
 *   so they never reach the counts (the fraud guard).
 * - ad_daily_stats: views, taps and hides per ad, day, spot and TODA/town.
 * - ad_daily_reach: passengers reached per ad and day, and how many were reached for the first time
 *   (their sum is the campaign's reach). No passenger is named in either table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ad_events', function (Blueprint $table) {
            $table->boolean('is_counted')->default(true)->after('occurred_at');
        });

        Schema::create('ad_daily_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('ad_campaign_id')->constrained('ad_campaigns')->cascadeOnDelete();
            $table->date('day');
            $table->string('placement', 20);
            $table->foreignUuid('toda_id')->nullable()->constrained('todas')->nullOnDelete();
            $table->string('town', 100)->nullable();
            $table->unsignedInteger('views')->default(0);
            $table->unsignedInteger('taps')->default(0);
            $table->unsignedInteger('hides')->default(0);
            $table->unsignedInteger('blocked_taps')->default(0);
            $table->timestamps();

            $table->index(['ad_campaign_id', 'day']);
            $table->index('day');
        });

        Schema::create('ad_daily_reach', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('ad_campaign_id')->constrained('ad_campaigns')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('reach')->default(0);
            $table->unsignedInteger('new_reach')->default(0);
            $table->unsignedInteger('capped')->default(0);
            $table->timestamps();

            $table->unique(['ad_campaign_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_daily_reach');
        Schema::dropIfExists('ad_daily_stats');
        Schema::table('ad_events', fn (Blueprint $table) => $table->dropColumn('is_counted'));
    }
};
