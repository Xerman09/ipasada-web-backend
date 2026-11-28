<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sign-up details: name parts, birth date and sex on users; a home address on the
 * passenger profile; a relationship on emergency contacts. Plus the phones each
 * account has proven it owns, for the texted code on a new phone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('first_name', 50)->nullable()->after('full_name');
            $table->string('middle_name', 50)->nullable()->after('first_name');
            $table->string('last_name', 50)->nullable()->after('middle_name');
            $table->date('birth_date')->nullable()->after('email');
            $table->enum('sex', ['MALE', 'FEMALE'])->nullable()->after('birth_date');
        });

        Schema::table('passenger_profiles', function (Blueprint $table) {
            $table->string('address_street', 150)->nullable()->after('user_id');
            $table->string('address_barangay', 100)->nullable()->after('address_street');
            $table->string('address_city', 100)->nullable()->after('address_barangay');
        });

        Schema::table('user_emergency_contacts', function (Blueprint $table) {
            $table->string('relationship', 50)->nullable()->after('contact_name');
        });

        Schema::create('user_trusted_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('device_fingerprint', 255);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'device_fingerprint']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_trusted_devices');
        Schema::table('user_emergency_contacts', fn (Blueprint $table) => $table->dropColumn('relationship'));
        Schema::table('passenger_profiles', fn (Blueprint $table) => $table->dropColumn(['address_street', 'address_barangay', 'address_city']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['first_name', 'middle_name', 'last_name', 'birth_date', 'sex']));
    }
};
