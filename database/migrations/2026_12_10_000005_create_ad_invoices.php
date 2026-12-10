<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 33.8: advertisers pay per 1,000 views plus per tap, invoiced monthly. */
return new class extends Migration
{
    public function up(): void
    {
        // Blank means the standard rates on the Configuration page.
        Schema::table('advertisers', function (Blueprint $table) {
            $table->decimal('rate_per_1000_views', 8, 2)->nullable()->after('notes');
            $table->decimal('rate_per_tap', 8, 2)->nullable()->after('rate_per_1000_views');
        });

        Schema::create('ad_invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number', 30)->unique();               // INV-2026-11-0001
            $table->foreignUuid('advertiser_id')->constrained('advertisers');
            $table->char('period', 7);                             // YYYY-MM
            $table->unsignedInteger('views');
            $table->unsignedInteger('taps');
            $table->decimal('rate_per_1000_views', 8, 2);
            $table->decimal('rate_per_tap', 8, 2);
            $table->decimal('total', 12, 2);
            $table->string('status', 10)->default('ISSUED');      // ISSUED | PAID | VOID
            $table->date('due_on');
            $table->timestamp('paid_at')->nullable();
            $table->string('paid_via', 10)->nullable();            // GCASH | MAYA | BANK | CASH
            $table->string('payment_reference', 120)->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->unique(['advertiser_id', 'period']);
            $table->index(['status', 'due_on']);
        });

        Schema::create('ad_invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('ad_invoice_id')->constrained('ad_invoices')->cascadeOnDelete();
            $table->foreignUuid('ad_campaign_id')->constrained('ad_campaigns');
            $table->unsignedInteger('views');
            $table->unsignedInteger('taps');
            $table->decimal('amount', 12, 2);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_invoice_lines');
        Schema::dropIfExists('ad_invoices');
        Schema::table('advertisers', fn (Blueprint $table) => $table->dropColumn(['rate_per_1000_views', 'rate_per_tap']));
    }
};
