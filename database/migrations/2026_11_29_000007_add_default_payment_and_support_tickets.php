<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A passenger's default way to pay (picked first on the fare screen), and support tickets:
 * "Contact support" and "Report a problem with a ride" from the app, answered in the portal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('default_payment_method', ['CASH', 'GCASH', 'MAYA'])->default('CASH')->after('notify_promos');
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users');
            $table->foreignUuid('booking_id')->nullable()->constrained('bookings');
            $table->enum('category', ['RIDE_ISSUE', 'LOST_ITEM', 'PAYMENT', 'SAFETY', 'ACCOUNT', 'OTHER']);
            $table->text('message');
            $table->enum('status', ['OPEN', 'IN_PROGRESS', 'RESOLVED'])->default('OPEN')->index();
            $table->text('reply')->nullable();
            $table->foreignUuid('replied_by')->nullable()->constrained('users');
            $table->timestamp('replied_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->customSoftDeletes();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_tickets');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('default_payment_method'));
    }
};
