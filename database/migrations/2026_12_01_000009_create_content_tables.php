<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Content admins edit without an app release.
 *  - help_articles: Help center questions and answers for the passenger app, the Rider app, or both.
 *  - legal_documents: versions of the Terms of Service and Privacy Policy. One published version
 *    per document is current; publishing a version marked requires_reaccept asks every signed-in
 *    user to accept it again (their acceptance is a new user_consents row).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('help_articles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->enum('app', ['PASSENGER', 'DRIVER', 'BOTH']);
            $table->string('question', 200);
            $table->text('answer');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_published')->default(true);
            $table->foreignUuid('updated_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['app', 'is_published', 'sort_order']);
        });

        Schema::create('legal_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->enum('doc', ['TERMS_OF_SERVICE', 'PRIVACY_POLICY']);
            $table->string('version', 20);
            $table->string('title', 150);
            $table->date('effective_on');
            $table->text('intro');
            $table->json('sections');
            $table->string('change_summary', 500)->nullable();
            $table->enum('status', ['DRAFT', 'PUBLISHED', 'RETIRED'])->default('DRAFT');
            $table->boolean('requires_reaccept')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users');
            $table->foreignUuid('published_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->unique(['doc', 'version']);
            $table->index(['doc', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_documents');
        Schema::dropIfExists('help_articles');
    }
};
