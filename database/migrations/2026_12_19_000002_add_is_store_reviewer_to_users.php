<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 41: App Store and Google Play reviewers abroad cannot receive a PH texted code.
 * An admin flags a demo driver or passenger account, which then signs in on a new phone
 * with the phone number and password alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_store_reviewer')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_store_reviewer');
        });
    }
};
