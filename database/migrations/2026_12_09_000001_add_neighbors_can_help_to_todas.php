<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TODA areas: a ride is served by the TODA whose area holds the pickup. When this is on and
 * that TODA has no driver waiting, another TODA in the same town may take it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('todas', function (Blueprint $table) {
            $table->boolean('neighbors_can_help')->default(false)->after('boundary_polygon');
        });
    }

    public function down(): void
    {
        Schema::table('todas', function (Blueprint $table) {
            $table->dropColumn('neighbors_can_help');
        });
    }
};
