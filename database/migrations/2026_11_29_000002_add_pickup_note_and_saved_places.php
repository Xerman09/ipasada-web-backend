<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ideas from Philippine ride apps: a note for the driver at pickup (a landmark, the gate
 * colour), and the passenger's saved places (Home, Work, others) for one-tap drop-offs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->string('pickup_note', 200)->nullable()->after('pickup_address');
        });

        Schema::create('passenger_saved_places', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('label', ['HOME', 'WORK', 'OTHER']);
            $table->string('name', 80);
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->timestamps();

            $table->index(['user_id', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passenger_saved_places');
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn('pickup_note'));
    }
};
