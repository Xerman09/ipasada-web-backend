<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 24: pabili (the driver buys something and brings it) and padala (the driver carries a
 * parcel). An errand is a solo booking plus this record: what to buy or carry, the errand fee,
 * and photo proof at pickup and delivery.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('errands', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('booking_id')->unique()->constrained('bookings');
            $table->enum('kind', ['PABILI', 'PADALA']);
            $table->string('items', 500);
            // PABILI: the most the passenger will pay for the items; the driver pays the store.
            $table->decimal('budget', 10, 2)->nullable();
            $table->decimal('errand_fee', 10, 2)->default(0);
            // PADALA: who receives the parcel at the drop-off.
            $table->string('recipient_name', 120)->nullable();
            $table->string('recipient_phone', 20)->nullable();
            // PABILI: what the items really cost (from the receipt), paid back to the driver in cash.
            $table->decimal('item_cost', 10, 2)->nullable();
            $table->string('pickup_photo_path')->nullable();
            $table->timestamp('picked_up_at')->nullable();
            $table->string('delivery_photo_path')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['kind', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('errands');
    }
};
