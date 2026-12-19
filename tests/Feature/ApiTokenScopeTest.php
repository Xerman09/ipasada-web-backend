<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\ApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * VULN-015: API tokens are tied to the role they were issued for, and staff tokens are short.
 */
class ApiTokenScopeTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, string $phone = '+639171110001'): User
    {
        return User::create([
            'full_name' => 'Token '.$role->value, 'phone_number' => $phone, 'password' => Hash::make('Secret#Pass1'),
            'role' => $role, 'phone_verified_at' => now(),
        ]);
    }

    private function me(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson('/api/v1/auth/me');
    }

    public function test_app_sign_in_gives_a_role_bound_token_without_a_short_expiry(): void
    {
        $passenger = $this->user(UserRole::PASSENGER);
        $passenger->forceFill(['is_store_reviewer' => true])->save();

        $token = $this->postJson('/api/v1/auth/login', ['phone_number' => $passenger->phone_number, 'password' => 'Secret#Pass1', 'app' => 'customer'])
            ->assertOk()->json('token');

        $stored = PersonalAccessToken::findToken($token);
        $this->assertSame(['role:PASSENGER'], $stored->abilities);
        $this->assertNull($stored->expires_at, 'app accounts keep the 90-day sign-in');
        $this->me($token)->assertOk();
    }

    public function test_staff_tokens_end_after_twelve_hours(): void
    {
        $president = $this->user(UserRole::TODA_PRESIDENT);
        $token = ApiTokens::issue($president, 'toda-phone');

        $stored = PersonalAccessToken::findToken($token);
        $this->assertSame(['role:TODA_PRESIDENT'], $stored->abilities);
        $this->assertEqualsWithDelta(now()->addHours(12)->timestamp, $stored->expires_at->timestamp, 5);
        $this->me($token)->assertOk();

        $this->travel(11)->hours();
        $this->me($token)->assertOk();
        $this->travel(2)->hours();
        $this->me($token)->assertUnauthorized();
    }

    public function test_a_token_stops_working_when_the_account_changes_role(): void
    {
        $user = $this->user(UserRole::PASSENGER);
        $token = ApiTokens::issue($user, 'phone');
        $this->me($token)->assertOk();

        $user->update(['role' => UserRole::ADMIN]);
        $this->me($token)->assertUnauthorized();
    }

    public function test_old_unscoped_tokens_still_work_for_app_accounts_but_not_for_staff(): void
    {
        $driver = $this->user(UserRole::DRIVER);
        $admin = $this->user(UserRole::ADMIN, '+639171110002');

        $this->me($driver->createToken('old')->plainTextToken)->assertOk();
        $this->me($admin->createToken('old')->plainTextToken)->assertUnauthorized();
    }
}
