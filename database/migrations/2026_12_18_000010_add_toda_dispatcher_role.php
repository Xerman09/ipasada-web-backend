<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 39.3: terminal staff a TODA president signs up. They sign in to the portal (password and
 * texted code) and can only book rides for walk-ins and callers of their own TODA.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE users MODIFY role ENUM('SUPER_ADMIN','ADMIN','TODA_PRESIDENT','DRIVER','PASSENGER','LGU','TODA_DISPATCHER') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("UPDATE users SET role = 'PASSENGER', is_active = 0 WHERE role = 'TODA_DISPATCHER'");
        DB::statement("ALTER TABLE users MODIFY role ENUM('SUPER_ADMIN','ADMIN','TODA_PRESIDENT','DRIVER','PASSENGER','LGU') NOT NULL");
    }
};
