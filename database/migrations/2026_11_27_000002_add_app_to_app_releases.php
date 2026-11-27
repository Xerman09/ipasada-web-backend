<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 9.7: there are two Android apps (iTrike for passengers, iTrike Rider for drivers), each
 * with its own APK and version codes, so every release names the app it is for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_releases', function (Blueprint $table) {
            $table->string('app', 20)->default('customer')->after('id');
            $table->index(['app', 'is_active', 'version_code']);
        });
    }

    public function down(): void
    {
        Schema::table('app_releases', function (Blueprint $table) {
            $table->dropIndex(['app', 'is_active', 'version_code']);
            $table->dropColumn('app');
        });
    }
};
