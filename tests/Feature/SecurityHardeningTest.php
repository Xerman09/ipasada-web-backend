<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 18: findings from the security review that are now enforced. */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_app_sign_ins_expire_after_90_days(): void
    {
        $user = User::factory()->role(UserRole::PASSENGER)->create();
        $token = $user->createToken('phone')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

        $this->travel(91)->days();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_load_test_accounts_are_never_made_in_production(): void
    {
        $this->app['env'] = 'production';
        $this->artisan('itrike:loadtest:tokens 3')->assertFailed();
        $this->assertSame(0, User::where('phone_number', 'like', '+63999%')->count());
    }
}
