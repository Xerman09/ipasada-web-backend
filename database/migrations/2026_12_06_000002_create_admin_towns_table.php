<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admins per town: the towns an ADMIN looks after (App\Support\TownScope). An admin with no rows
 * here covers every town, as before; a super admin always does. Linked by town id, so renaming a
 * town keeps the assignment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_towns', function (Blueprint $table) {
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('town_id')->constrained('towns')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->primary(['user_id', 'town_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_towns');
    }
};
