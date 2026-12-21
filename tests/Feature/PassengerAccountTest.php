<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\PassengerProfile;
use App\Models\PassengerSavedPlace;
use App\Models\SystemActivityLog;
use App\Models\SystemConfiguration;
use App\Models\User;
use App\Models\UserConsent;
use App\Models\UserEmergencyContact;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** The passenger app's Account tab: own details, consents, data export, account deletion. */
class PassengerAccountTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function passenger(string $tier = 'TIER_1_BASIC'): User
    {
        $user = User::create([
            'full_name' => 'Ana Santos Reyes', 'first_name' => 'Ana', 'middle_name' => 'Santos', 'last_name' => 'Reyes',
            'phone_number' => '+6390060000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'Secret-pass1', 'role' => UserRole::PASSENGER,
            'birth_date' => '1995-08-21', 'sex' => 'FEMALE', 'email' => 'ana@example.com',
        ]);
        PassengerProfile::create([
            'user_id' => $user->id, 'kyc_tier' => $tier,
            'address_street' => '12 Mabini St', 'address_barangay' => 'Poblacion', 'address_city' => 'Tanauan',
        ]);

        return $user;
    }

    private function edit(array $overrides = []): array
    {
        return [
            'first_name' => 'Ana', 'middle_name' => 'Santos', 'last_name' => 'Reyes', 'birth_date' => '1995-08-21', 'sex' => 'FEMALE',
            'email' => 'ana@example.com', 'address_street' => '12 Mabini St', 'address_barangay' => 'Poblacion', 'address_city' => 'Tanauan',
            ...$overrides,
        ];
    }

    public function test_me_returns_the_passengers_sign_up_details(): void
    {
        $this->actingAs($this->passenger(), 'sanctum');

        $this->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('email', 'ana@example.com')
            ->assertJsonPath('birth_date', '1995-08-21')
            ->assertJsonPath('sex', 'FEMALE')
            ->assertJsonPath('passenger_profile.address_barangay', 'Poblacion')
            ->assertJsonPath('passenger_profile.address_city', 'Tanauan')
            ->assertJsonPath('passenger_profile.kyc_tier', 'TIER_1_BASIC');
    }

    public function test_the_game_is_off_until_an_admin_turns_it_on_and_drivers_never_get_it(): void
    {
        $this->actingAs($this->passenger(), 'sanctum');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('game_enabled', false);
        $this->seed(SystemConfigurationSeeder::class);
        $this->getJson('/api/v1/auth/me')->assertJsonPath('game_enabled', false);

        $admin = User::create(['full_name' => 'Admin', 'phone_number' => '+639006009901', 'password' => 'Secret-pass1', 'role' => UserRole::ADMIN])->fresh();
        $values = SystemConfiguration::pluck('value', 'key')->all();
        $this->actingAs($admin)->put(route('admin.config.update'), ['values' => ['GAME_ENABLED' => 'yes'] + $values])->assertSessionHasErrors('values.GAME_ENABLED');
        $this->actingAs($admin)->put(route('admin.config.update'), ['values' => ['GAME_ENABLED' => '1'] + $values])->assertSessionHasNoErrors();

        $this->actingAs($this->passenger(), 'sanctum');
        $this->getJson('/api/v1/auth/me')->assertJsonPath('game_enabled', true);
        $driver = User::create(['full_name' => 'Ben', 'phone_number' => '+639006009902', 'password' => 'Secret-pass1', 'role' => UserRole::DRIVER])->fresh();
        $this->actingAs($driver, 'sanctum');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonMissingPath('game_enabled');
    }

    public function test_a_basic_passenger_can_edit_their_details(): void
    {
        $user = $this->passenger();
        $this->actingAs($user, 'sanctum');

        $this->patchJson('/api/v1/me/profile', $this->edit([
            'first_name' => ' Ma.  Niña ', 'middle_name' => '', 'last_name' => 'Dela Cruz', 'email' => 'NINA@Example.com',
            'address_street' => '', 'address_city' => 'Lipa',
        ]))->assertOk()
            ->assertJsonPath('full_name', 'Ma. Niña Dela Cruz')
            ->assertJsonPath('middle_name', null)
            ->assertJsonPath('email', 'nina@example.com')
            ->assertJsonPath('passenger_profile.address_street', null)
            ->assertJsonPath('passenger_profile.address_city', 'Lipa');

        $this->assertSame('Ma. Niña Dela Cruz', $user->fresh()->full_name);
    }

    public function test_profile_edit_is_validated(): void
    {
        $this->actingAs($this->passenger(), 'sanctum');

        $this->patchJson('/api/v1/me/profile', $this->edit(['first_name' => 'R2D2']))->assertJsonValidationErrors('first_name');
        $this->patchJson('/api/v1/me/profile', $this->edit(['birth_date' => now()->addDay()->format('Y-m-d')]))->assertJsonValidationErrors('birth_date');
        $this->patchJson('/api/v1/me/profile', $this->edit(['sex' => 'OTHER']))->assertJsonValidationErrors('sex');
        $this->patchJson('/api/v1/me/profile', $this->edit(['email' => 'not-an-email']))->assertJsonValidationErrors('email');
        $this->patchJson('/api/v1/me/profile', $this->edit(['address_city' => '']))->assertJsonValidationErrors('address_city');
    }

    public function test_a_verified_passenger_cannot_change_name_or_birthday(): void
    {
        $this->actingAs($this->passenger('TIER_2_VERIFIED'), 'sanctum');

        $this->patchJson('/api/v1/me/profile', $this->edit(['last_name' => 'Cruz']))->assertStatus(422)->assertJsonValidationErrors('first_name');
        $this->patchJson('/api/v1/me/profile', $this->edit(['birth_date' => '1990-01-01']))->assertStatus(422);
        // Everything else can still change.
        $this->patchJson('/api/v1/me/profile', $this->edit(['address_city' => 'Lipa', 'email' => null]))->assertOk()
            ->assertJsonPath('email', null)->assertJsonPath('passenger_profile.address_city', 'Lipa');
    }

    public function test_drivers_cannot_use_the_passenger_profile_edit(): void
    {
        $driver = User::create(['full_name' => 'Dan', 'phone_number' => '+639006009999', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        $this->actingAs($driver, 'sanctum');

        $this->patchJson('/api/v1/me/profile', $this->edit())->assertForbidden();
    }

    public function test_emergency_contacts_carry_a_relationship(): void
    {
        $this->actingAs($this->passenger(), 'sanctum');

        $this->postJson('/api/v1/me/emergency-contacts', ['contact_name' => ' Rosa  Reyes', 'relationship' => 'Mother', 'contact_phone' => '+639181119999'])
            ->assertCreated()->assertJsonPath('contact_name', 'Rosa Reyes')->assertJsonPath('relationship', 'Mother');
        $this->postJson('/api/v1/me/emergency-contacts', ['contact_name' => 'Jun', 'contact_phone' => '+639181118888'])
            ->assertCreated()->assertJsonPath('relationship', null);

        $this->getJson('/api/v1/me/emergency-contacts')->assertOk()
            ->assertJsonPath('0.relationship', 'Mother')
            ->assertJsonPath('1.relationship', null);
    }

    public function test_preferences_default_to_english_and_no_promos_and_can_change(): void
    {
        $this->actingAs($this->passenger(), 'sanctum');

        $this->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('preferences.locale', 'en')
            ->assertJsonPath('preferences.notify_ride_updates', true)
            ->assertJsonPath('preferences.notify_promos', false);

        $this->patchJson('/api/v1/me/preferences', ['locale' => 'fil', 'notify_promos' => true])->assertOk()
            ->assertJsonPath('locale', 'fil')->assertJsonPath('notify_promos', true);
        $this->patchJson('/api/v1/me/preferences', ['notify_promos' => false])->assertOk()
            ->assertJsonPath('locale', 'fil')->assertJsonPath('notify_promos', false);
        $this->patchJson('/api/v1/me/preferences', ['locale' => 'es'])->assertJsonValidationErrors('locale');
    }

    private function booking(User $p, string $status): Booking
    {
        return Booking::create([
            'passenger_id' => $p->id, 'trip_type' => 'IRIDE', 'status' => $status,
            'pickup_location' => new Point(14.07, 121.32, 4326), 'dropoff_location' => new Point(14.08, 121.33, 4326),
            'dropoff_address' => 'Market', 'calculated_fare' => 20, 'boarding_pin' => '1234', 'share_token' => Str::random(32),
        ]);
    }

    public function test_consents_list_type_version_and_date_without_ip(): void
    {
        $user = $this->passenger();
        UserConsent::create(['user_id' => $user->id, 'consent_type' => 'PRIVACY_POLICY', 'policy_version' => '1.1', 'ip_address' => '10.0.0.5', 'consented_at' => now()->subDay()]);
        UserConsent::create(['user_id' => $user->id, 'consent_type' => 'TERMS_OF_SERVICE', 'policy_version' => '1.0', 'ip_address' => '10.0.0.5', 'consented_at' => now()]);
        $this->actingAs($user, 'sanctum');

        $res = $this->getJson('/api/v1/me/consents')->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.consent_type', 'TERMS_OF_SERVICE')
            ->assertJsonPath('1.policy_version', '1.1');
        $this->assertStringNotContainsString('10.0.0.5', $res->getContent());
    }

    public function test_data_export_has_the_passengers_own_data(): void
    {
        $user = $this->passenger();
        UserEmergencyContact::create(['user_id' => $user->id, 'contact_name' => 'Rosa', 'relationship' => 'Mother', 'contact_phone' => '+639181119999']);
        PassengerSavedPlace::create(['user_id' => $user->id, 'label' => 'HOME', 'name' => 'Home', 'latitude' => 14.08, 'longitude' => 121.33]);
        $this->booking($user, 'COMPLETED');
        $this->booking($this->passenger(), 'COMPLETED');
        $this->actingAs($user, 'sanctum');

        $res = $this->getJson('/api/v1/me/data-export')->assertOk()
            ->assertJsonPath('account.email', 'ana@example.com')
            ->assertJsonPath('account.passenger_profile.address_city', 'Tanauan')
            ->assertJsonPath('emergency_contacts.0.relationship', 'Mother')
            ->assertJsonPath('saved_places.0.label', 'HOME')
            ->assertJsonCount(1, 'rides')
            ->assertJsonPath('rides.0.dropoff.address', 'Market');
        $this->assertStringNotContainsString('boarding_pin', $res->getContent());
        $this->assertStringNotContainsString('"password"', $res->getContent());
    }

    public function test_delete_account_needs_the_password_and_no_open_ride_or_debt(): void
    {
        $user = $this->passenger();
        $this->actingAs($user, 'sanctum');

        $this->deleteJson('/api/v1/me', ['password' => 'wrong'])->assertJsonValidationErrors('password');

        $ride = $this->booking($user, 'ACCEPTED');
        $this->deleteJson('/api/v1/me', ['password' => 'Secret-pass1'])->assertStatus(409);
        $ride->update(['status' => 'COMPLETED']);

        $user->passengerProfile->update(['unpaid_penalty_balance' => 30]);
        $this->deleteJson('/api/v1/me', ['password' => 'Secret-pass1'])->assertStatus(409);
        $this->assertFalse($user->fresh()->is_delete);
    }

    public function test_delete_account_erases_personal_data_and_frees_the_number(): void
    {
        $user = $this->passenger();
        $phone = $user->phone_number;
        $token = $user->createToken('itrike-customer')->plainTextToken;
        UserEmergencyContact::create(['user_id' => $user->id, 'contact_name' => 'Rosa', 'relationship' => 'Mother', 'contact_phone' => '+639181119999']);
        PassengerSavedPlace::create(['user_id' => $user->id, 'label' => 'HOME', 'name' => 'Home', 'latitude' => 14.08, 'longitude' => 121.33]);
        $ride = $this->booking($user, 'COMPLETED');

        $this->withToken($token)->deleteJson('/api/v1/me', ['password' => 'Secret-pass1'])->assertOk();

        $gone = User::withoutGlobalScopes()->find($user->id);
        $this->assertTrue($gone->is_delete);
        $this->assertSame('Deleted passenger', $gone->full_name);
        $this->assertNull($gone->email);
        $this->assertNull($gone->birth_date);
        $this->assertNotSame($phone, $gone->phone_number);
        $this->assertSame(0, $gone->tokens()->count());
        $this->assertSame(0, PassengerSavedPlace::where('user_id', $user->id)->count());
        $this->assertDatabaseMissing('user_emergency_contacts', ['contact_phone' => '+639181119999']);
        $this->assertDatabaseMissing('passenger_profiles', ['address_city' => 'Tanauan']);
        // The ride record stays for safety reports.
        $this->assertDatabaseHas('bookings', ['id' => $ride->id, 'passenger_id' => $user->id]);
        // The erase did not copy the old details into a new audit row.
        $this->assertSame(0, SystemActivityLog::where('old_values', 'like', '%ana@example.com%')->count());
        $this->assertSame(1, SystemActivityLog::where('action', 'deleted')->where('new_values', 'like', '%is_delete%')->count());
        // The number is free to sign up again.
        $this->assertFalse(User::withoutGlobalScopes()->where('phone_number', $phone)->exists());
    }
}
