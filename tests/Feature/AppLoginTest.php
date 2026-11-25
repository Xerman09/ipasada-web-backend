<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AppLoginTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role, string $phone): User
    {
        return User::create([
            'full_name' => 'Test '.$role->value, 'phone_number' => $phone,
            'password' => Hash::make('test-pass-123'), 'role' => $role, 'phone_verified_at' => now(),
        ]);
    }

    public function test_rider_and_passenger_get_a_token_for_their_own_app(): void
    {
        $this->makeUser(UserRole::DRIVER, '+639171111111');
        $this->makeUser(UserRole::PASSENGER, '+639172222222');

        $token = $this->postJson('/api/v1/auth/login', ['phone_number' => '+639171111111', 'password' => 'test-pass-123', 'app' => 'rider'])
            ->assertOk()->assertJsonPath('user.role', 'DRIVER')->json('token');
        $this->withToken($token)->getJson('/api/v1/user')->assertOk()->assertJsonPath('phone_number', '+639171111111');

        $this->postJson('/api/v1/auth/login', ['phone_number' => '+639172222222', 'password' => 'test-pass-123', 'app' => 'customer'])
            ->assertOk()->assertJsonPath('user.role', 'PASSENGER');
    }

    public function test_wrong_app_wrong_password_and_portal_roles_are_refused(): void
    {
        $this->makeUser(UserRole::DRIVER, '+639171111111');
        $this->makeUser(UserRole::ADMIN, '+639173333333');

        $this->postJson('/api/v1/auth/login', ['phone_number' => '+639171111111', 'password' => 'test-pass-123', 'app' => 'customer'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['phone_number' => '+639171111111', 'password' => 'nope'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['phone_number' => '+639173333333', 'password' => 'test-pass-123'])->assertStatus(422);
    }
}
