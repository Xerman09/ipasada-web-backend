<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 38.3: a TODA can set its own pabili limit below the system's ERRAND_MAX_BUDGET (its
 * drivers pay the store first). Null: the system limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('todas', function (Blueprint $table) {
            $table->unsignedSmallInteger('pabili_max_budget')->nullable()->after('neighbors_can_help');
        });
    }

    public function down(): void
    {
        Schema::table('todas', function (Blueprint $table) {
            $table->dropColumn('pabili_max_budget');
        });
    }
};
