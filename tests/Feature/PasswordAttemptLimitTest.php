<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\PasswordAttemptLimit;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** Wrong passwords for one number are capped at 30 a day, whatever IP they come from. */
class PasswordAttemptLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(SystemConfigurationSeeder::class);
    }

    public function test_the_portal_stops_guessing_from_many_ips(): void
    {
        $admin = User::factory()->role(UserRole::ADMIN)->create(['phone_number' => '+639170001111', 'password' => 'Secret12345']);

        // 30 wrong passwords, 4 per IP so the per-IP limit never kicks in.
        for ($i = 0; $i < PasswordAttemptLimit::MAX_PER_DAY; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.1.'.intdiv($i, 4).'.1'])
                ->post('/login', ['phone_number' => $admin->phone_number, 'password' => 'wrong-'.$i])->assertSessionHasErrors('phone_number');
        }

        // Now even the right password from a new IP is refused for today.
        $this->withServerVariables(['REMOTE_ADDR' => '10.2.0.1'])->post('/login', ['phone_number' => $admin->phone_number, 'password' => 'Secret12345'])
            ->assertSessionHasErrors(['phone_number' => 'Too many wrong passwords for this number today. Ask a super admin to check your account, or try again tomorrow.']);
        $this->assertNull(session('login.pending'));

        $this->travel(25)->hours();
        $this->withServerVariables(['REMOTE_ADDR' => '10.2.0.2'])->post('/login', ['phone_number' => $admin->phone_number, 'password' => 'Secret12345'])
            ->assertSessionHasNoErrors();
    }

    public function test_the_app_blocks_passwords_but_still_allows_a_texted_code(): void
    {
        $user = User::factory()->role(UserRole::PASSENGER)->create(['phone_number' => '+639170002222', 'password' => 'Secret12345']);
        for ($i = 0; $i < PasswordAttemptLimit::MAX_PER_DAY; $i++) {
            PasswordAttemptLimit::failed($user->phone_number);
        }

        $this->postJson('/api/v1/auth/login', ['phone_number' => $user->phone_number, 'password' => 'Secret12345', 'app' => 'customer'])
            ->assertStatus(422)->assertJsonPath('errors.phone_number.0', 'Too many wrong passwords for this number today. Sign in with a texted code instead, or try again tomorrow.');

        // A texted code still signs the owner in.
        $phone = $user->phone_number;
        Redis::del("otp:{$phone}", "otp:attempts:{$phone}", "otp:throttle:phone:{$phone}", 'otp:throttle:ip:10.7.7.7');
        $this->withServerVariables(['REMOTE_ADDR' => '10.7.7.7'])->postJson('/api/v1/auth/otp/send', ['phone_number' => $phone])->assertOk();
        $this->postJson('/api/v1/auth/login', ['phone_number' => $phone, 'otp' => '123456', 'app' => 'customer'])->assertOk()->assertJsonStructure(['token']);
        Redis::del("otp:{$phone}", "otp:attempts:{$phone}", "otp:throttle:phone:{$phone}", 'otp:throttle:ip:10.7.7.7');
        $this->app['auth']->forgetGuards();

        // A wrong password is counted; a right one is not.
        RateLimiter::clear(PasswordAttemptLimit::key($user->phone_number));
        $this->postJson('/api/v1/auth/login', ['phone_number' => $user->phone_number, 'password' => 'nope', 'app' => 'customer'])->assertStatus(422);
        $this->assertSame(1, RateLimiter::attempts(PasswordAttemptLimit::key($user->phone_number)));
    }
}
