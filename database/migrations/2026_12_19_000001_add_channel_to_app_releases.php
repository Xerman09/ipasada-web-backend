<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 41.5: a release now says where it is installed from. Existing rows are APK downloads;
 * Google Play and App Store releases have no APK link (the app opens the store page instead).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_releases', function (Blueprint $table) {
            $table->string('channel', 12)->default('apk')->after('app');
            $table->text('apk_download_url')->nullable()->change();
            $table->index(['app', 'channel', 'version_code']);
        });
    }

    public function down(): void
    {
        Schema::table('app_releases', function (Blueprint $table) {
            $table->dropIndex(['app', 'channel', 'version_code']);
            $table->dropColumn('channel');
        });
    }
};
