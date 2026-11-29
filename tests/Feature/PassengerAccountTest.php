<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\PassengerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The passenger app's Account tab: own details, editing them, emergency contacts. */
class PassengerAccountTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function passenger(string $tier = 'TIER_1_BASIC'): User
    {
        $user = User::create([
            'full_name' => 'Ana Santos Reyes', 'first_name' => 'Ana', 'middle_name' => 'Santos', 'last_name' => 'Reyes',
            'phone_number' => '+6390060000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => UserRole::PASSENGER,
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
}
