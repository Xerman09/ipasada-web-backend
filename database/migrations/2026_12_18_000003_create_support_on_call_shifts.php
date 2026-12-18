<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 37.5: the weekly on-call rota for late support requests. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_on_call_shifts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday'); // 1 Monday ... 7 Sunday
            $table->unsignedTinyInteger('start_hour'); // 0-23, Manila time
            $table->unsignedTinyInteger('end_hour'); // 1-24
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['weekday', 'start_hour']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_on_call_shifts');
    }
};
