<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * App preferences from the Account tab: the app language and whether the person wants
 * promos and news. Ride updates are always sent, so they have no switch. Promos are
 * opt-in (off by default), as RA 10173 asks for marketing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('locale', 5)->default('en')->after('fcm_token');
            $table->boolean('notify_promos')->default(false)->after('locale');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['locale', 'notify_promos']));
    }
};
