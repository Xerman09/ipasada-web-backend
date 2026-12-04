<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Phase 28: towns as their own records. TODAs, fare ordinances, road restrictions, LGU accounts
 * and ads already name their town (lgu_municipality); this table lists those towns with a
 * status (open, being set up, paused), contact details and settings that differ per town
 * (commission rate, errand fees). The name stays the link, so renaming a town updates them all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('towns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100)->unique();
            $table->string('province', 100)->nullable();
            $table->enum('status', ['ACTIVE', 'SETUP', 'PAUSED'])->default('ACTIVE');
            $table->string('hotline_phone', 20)->nullable();
            $table->string('support_email', 150)->nullable();
            $table->json('settings')->nullable();      // per-town overrides of a few system settings
            $table->string('notes', 500)->nullable();
            $table->foreignUuid('copied_from_id')->nullable()->constrained('towns');
            $table->date('launched_on')->nullable();
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index('status');
        });

        // Every town already named somewhere becomes an open town.
        $names = collect()
            ->merge(DB::table('todas')->pluck('lgu_municipality'))
            ->merge(DB::table('fare_ordinances')->pluck('lgu_municipality'))
            ->merge(DB::table('road_restrictions')->pluck('lgu_municipality'))
            ->merge(DB::table('users')->whereNotNull('lgu_municipality')->pluck('lgu_municipality'))
            ->map(fn ($n) => trim((string) $n))->filter()->unique(fn ($n) => mb_strtolower($n))->sort()->values();

        foreach ($names as $name) {
            DB::table('towns')->insert([
                'id' => (string) Str::uuid(), 'name' => $name, 'status' => 'ACTIVE',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('towns');
    }
};
