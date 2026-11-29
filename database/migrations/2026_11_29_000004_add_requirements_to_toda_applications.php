<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stricter TODA requirements: proof that the applicant is the elected president and the
 * accreditation's validity date are required; the association's registration (DOLE, CDA or SEC)
 * and the member list are optional. The TODA keeps its accreditation number and expiry so an
 * expired accreditation can be flagged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('toda_applications', function (Blueprint $table) {
            $table->date('accreditation_valid_until')->nullable()->after('accreditation_number');
            $table->enum('registration_agency', ['DOLE', 'CDA', 'SEC'])->nullable()->after('accreditation_valid_until');
            $table->string('registration_number', 60)->nullable()->after('registration_agency');
            $table->string('president_proof_file_path', 500)->nullable()->after('president_id_file_path');
            $table->string('registration_file_path', 500)->nullable()->after('president_proof_file_path');
            $table->string('member_list_file_path', 500)->nullable()->after('registration_file_path');
        });

        Schema::table('todas', function (Blueprint $table) {
            $table->string('accreditation_number', 60)->nullable()->after('lgu_municipality');
            $table->date('accreditation_valid_until')->nullable()->after('accreditation_number');
        });
    }

    public function down(): void
    {
        Schema::table('todas', fn (Blueprint $table) => $table->dropColumn(['accreditation_number', 'accreditation_valid_until']));
        Schema::table('toda_applications', fn (Blueprint $table) => $table->dropColumn([
            'accreditation_valid_until', 'registration_agency', 'registration_number',
            'president_proof_file_path', 'registration_file_path', 'member_list_file_path',
        ]));
    }
};
