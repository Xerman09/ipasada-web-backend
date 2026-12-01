<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Minutes each driver was online per Philippine day, counted from their trip GPS fixes and queue
 * heartbeats (at most one minute counted per clock minute). Feeds the driver-hours report.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_activity_days', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('driver_id')->constrained('users')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('online_minutes')->default(0);
            $table->timestamps();

            $table->unique(['driver_id', 'day']);
            $table->index('day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_activity_days');
    }
};
