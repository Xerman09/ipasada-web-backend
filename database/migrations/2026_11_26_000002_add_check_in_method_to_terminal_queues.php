<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** How the driver proved they were at the terminal: GPS geofence or the TERMINAL_CHECKIN QR poster. */
    public function up(): void
    {
        Schema::table('terminal_queues', function (Blueprint $table) {
            $table->enum('check_in_method', ['GPS', 'QR'])->default('GPS')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('terminal_queues', function (Blueprint $table) {
            $table->dropColumn('check_in_method');
        });
    }
};
