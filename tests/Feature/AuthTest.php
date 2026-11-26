<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\IdentityBlacklist;
use App\Models\Toda;
use App\Models\User;
use App\Services\OtpService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const PHONES = ['+639181110001', '+639181110002', '+639181110003', '+639181110004'];

    private const DEVICE = 'android:Pixel 8:abc123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->forgetOtpKeys();
    }

    protected function tearDown(): void
    {
        $this->forgetOtpKeys();
        parent::tearDown();
    }

    /** Only this test's keys; REDIS_PREFIX keeps them apart from dev data. */
    private function forgetOtpKeys(): void
    {
        foreach (self::PHONES as $p) {
            Redis::del("otp:{$p}", "otp:attempts:{$p}", "otp:throttle:phone:{$p}");
        }
        Redis::del('otp:throttle:ip:127.0.0.1');
        foreach (range(1, 20) as $i) {
            Redis::del("otp:throttle:ip:10.0.0.{$i}");
        }
    }

    /** Issues the mock OTP (123456) from a fresh IP so the per-IP limit does not interfere. */
    private function issueOtp(string $phone): void
    {
        static $ip = 0;
        app(OtpService::class)->sendOtp($phone, '10.0.0.'.(++$ip % 20 + 1));
    }

    private function passengerPayload(array $overrides = []): array
    {
        return [
            'phone_number' => self::PHONES[0],
            'otp' => '123456',
            'full_name' => 'Ana Reyes',
            'consent_given' => true,
            'device_fingerprint' => self::DEVICE,
            ...$overrides,
        ];
    }

    private function driverPayload(array $overrides = []): array
    {
        return [
            ...$this->passengerPayload(['full_name' => 'Ben Cruz']),
            'license_number' => 'N01-23-456789',
            'license_expiration_date' => now()->addYear()->toDateString(),
            ...$overrides,
        ];
    }

    private function makeUser(UserRole $role, string $phone, ?string $device = null): User
    {
        return User::create([
            'full_name' => 'Existing '.$role->value, 'phone_number' => $phone, 'password' => Hash::make('secret-pass'),
            'role' => $role, 'phone_verified_at' => now(), 'device_fingerprint' => $device,
        ]);
    }

    // --- OTP send -------------------------------------------------------------------------

    public function test_otp_send_returns_the_mock_code_locally(): void
    {
        $this->postJson('/api/v1/auth/otp/send', ['phone_number' => self::PHONES[0]])
            ->assertOk()->assertJson(['expires_in' => 300, 'mock_code' => '123456']);
    }

    public function test_otp_send_rejects_landlines_and_is_rate_limited(): void
    {
        $this->postJson('/api/v1/auth/otp/send', ['phone_number' => '+6321234567'])
            ->assertStatus(422)->assertJsonValidationErrors('phone_number');

        foreach (range(1, 3) as $_) {
            $this->postJson('/api/v1/auth/otp/send', ['phone_number' => self::PHONES[0]])->assertOk();
        }
        $this->postJson('/api/v1/auth/otp/send', ['phone_number' => self::PHONES[0]])
            ->assertStatus(429)->assertHeader('Retry-After');
    }

    // --- Passenger sign-up ----------------------------------------------------------------

    public function test_passenger_registration_creates_user_profile_consent_and_token(): void
    {
        $this->issueOtp(self::PHONES[0]);

        $res = $this->withHeader('User-Agent', 'iTrike/1.0 test')
            ->postJson('/api/v1/auth/register-passenger', $this->passengerPayload())
            ->assertCreated()->assertJsonPath('user.role', 'PASSENGER');

        $user = User::where('phone_number', self::PHONES[0])->firstOrFail();
        $this->assertNotNull($user->phone_verified_at);
        $this->assertSame(self::DEVICE, $user->device_fingerprint);
        $this->assertSame('TIER_1_BASIC', $user->passengerProfile->kyc_tier);
        $this->assertDatabaseHas('user_consents', [
            'user_id' => $user->id, 'consent_type' => 'PRIVACY_POLICY', 'ip_address' => '127.0.0.1', 'user_agent' => 'iTrike/1.0 test',
        ]);

        $this->withToken($res->json('token'))->getJson('/api/v1/auth/me')
            ->assertOk()->assertJsonPath('phone_number', self::PHONES[0])->assertJsonPath('passenger_profile.kyc_tier', 'TIER_1_BASIC');
    }

    public function test_registration_needs_a_valid_otp_and_consent(): void
    {
        $this->issueOtp(self::PHONES[0]);

        $this->postJson('/api/v1/auth/register-passenger', $this->passengerPayload(['otp' => '000000']))
            ->assertStatus(422)->assertJsonValidationErrors('otp');
        $this->postJson('/api/v1/auth/register-passenger', $this->passengerPayload(['consent_given' => false]))
            ->assertStatus(422)->assertJsonValidationErrors('consent_given');
        $this->postJson('/api/v1/auth/register-passenger', $this->passengerPayload(['phone_number' => self::PHONES[1]]))
            ->assertStatus(422)->assertJsonValidationErrors('otp');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_device_can_hold_at_most_two_accounts(): void
    {
        $this->makeUser(UserRole::PASSENGER, self::PHONES[1], self::DEVICE);
        $this->makeUser(UserRole::DRIVER, self::PHONES[2], self::DEVICE);
        $this->issueOtp(self::PHONES[0]);

        $this->postJson('/api/v1/auth/register-passenger', $this->passengerPayload())
            ->assertForbidden()->assertJsonPath('message', 'This phone already has the maximum of 2 iTrike accounts.');

        // A soft-deleted account no longer counts toward the cap.
        User::where('phone_number', self::PHONES[1])->first()->delete();
        $this->postJson('/api/v1/auth/register-passenger', $this->passengerPayload())->assertCreated();
    }

    public function test_an_existing_number_cannot_register_again(): void
    {
        $this->makeUser(UserRole::PASSENGER, self::PHONES[0]);
        $this->issueOtp(self::PHONES[0]);

        $this->postJson('/api/v1/auth/register-passenger', $this->passengerPayload())
            ->assertStatus(422)->assertJsonValidationErrors('phone_number');
    }

    // --- Driver sign-up -------------------------------------------------------------------

    public function test_driver_registration_creates_a_draft_profile(): void
    {
        $this->issueOtp(self::PHONES[0]);

        $this->postJson('/api/v1/auth/register-driver', $this->driverPayload(['license_number' => 'n01-23-456789']))
            ->assertCreated()->assertJsonPath('user.role', 'DRIVER');

        $profile = User::where('phone_number', self::PHONES[0])->first()->driverProfile;
        $this->assertSame('DRAFT', $profile->verification_status);
        $this->assertSame('N01-23-456789', $profile->license_number);
        $this->assertDatabaseCount('user_consents', 1);
    }

    public function test_blacklisted_license_is_rejected(): void
    {
        $admin = $this->makeUser(UserRole::ADMIN, self::PHONES[3]);
        IdentityBlacklist::create([
            'license_number_hash' => IdentityBlacklist::hashIdentifier('N01 23 456789'), 'reason' => 'Fraud', 'blacklisted_by' => $admin->id,
        ]);
        $this->issueOtp(self::PHONES[0]);

        $this->postJson('/api/v1/auth/register-driver', $this->driverPayload())->assertForbidden();
        $this->assertDatabaseMissing('users', ['phone_number' => self::PHONES[0]]);
    }

    public function test_expired_or_duplicate_license_is_rejected(): void
    {
        $this->issueOtp(self::PHONES[0]);
        $this->postJson('/api/v1/auth/register-driver', $this->driverPayload(['license_expiration_date' => now()->subDay()->toDateString()]))
            ->assertStatus(422)->assertJsonValidationErrors('license_expiration_date');

        $other = $this->makeUser(UserRole::DRIVER, self::PHONES[1]);
        DriverProfile::create(['user_id' => $other->id, 'license_number' => 'N01-23-456789']);
        $this->postJson('/api/v1/auth/register-driver', $this->driverPayload())
            ->assertStatus(422)->assertJsonValidationErrors('license_number');
    }

    // --- Sign-in, profile, FCM, sign-out --------------------------------------------------

    public function test_login_with_otp_or_password_and_app_role_check(): void
    {
        $this->makeUser(UserRole::DRIVER, self::PHONES[0]);
        $this->makeUser(UserRole::ADMIN, self::PHONES[1]);

        $this->issueOtp(self::PHONES[0]);
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'otp' => '123456', 'app' => 'rider'])
            ->assertOk()->assertJsonPath('user.role', 'DRIVER');
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'otp' => '123456'])
            ->assertStatus(422); // the code was used

        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'password' => 'secret-pass'])->assertOk();
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'password' => 'wrong'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'password' => 'secret-pass', 'app' => 'customer'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[1], 'password' => 'secret-pass'])->assertStatus(422);

        // TODA presidents sign in only when they ask for the toda app.
        $this->makeUser(UserRole::TODA_PRESIDENT, self::PHONES[2]);
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[2], 'password' => 'secret-pass'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[2], 'password' => 'secret-pass', 'app' => 'toda'])
            ->assertOk()->assertJsonPath('user.role', 'TODA_PRESIDENT');
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'password' => 'secret-pass', 'app' => 'toda'])->assertStatus(422);
    }

    public function test_me_returns_driver_toda_membership_and_fcm_token_and_logout_work(): void
    {
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $toda = Toda::firstOrFail();
        $driver = $this->makeUser(UserRole::DRIVER, self::PHONES[0]);
        DriverProfile::create(['user_id' => $driver->id, 'license_number' => 'X1', 'license_expiration_date' => '2029-06-30', 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $driver->id, 'toda_id' => $toda->id, 'body_number' => '042', 'approved_at' => now()]);

        $token = $driver->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('driver_profile.verification_status', 'APPROVED')
            // A calendar date, not a UTC timestamp that would read as 29 June in the apps.
            ->assertJsonPath('driver_profile.license_expiration_date', '2029-06-30')
            ->assertJsonPath('driver_profile.license_number', 'X1')
            ->assertJsonPath('toda_membership.toda_code', $toda->code)
            ->assertJsonPath('toda_membership.body_number', '042')
            ->assertJsonPath('active_vehicle', null);

        $this->withToken($token)->postJson('/api/v1/auth/fcm-token', ['fcm_token' => 'fcm-abc'])->assertOk();
        $this->assertSame('fcm-abc', $driver->fresh()->fcm_token);

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
