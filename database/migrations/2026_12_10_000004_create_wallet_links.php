<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 33.7: a passenger's GCash or Maya account linked through the gateway. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users');
            $table->string('gateway', 20);
            $table->string('method', 10);                       // GCASH | MAYA
            $table->string('link_ref', 100)->nullable()->unique(); // the gateway's token id
            $table->string('status', 10)->default('PENDING');   // PENDING | ACTIVE | ENDED
            $table->string('account_hint', 20)->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_links');
    }
};
