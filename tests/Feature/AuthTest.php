<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\IdentityBlacklist;
use App\Models\Toda;
use App\Models\User;
use App\Models\UserTrustedDevice;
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

    private const PASSWORD = 'Tricycle#2026';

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
            'first_name' => 'Ana',
            'middle_name' => 'Santos',
            'last_name' => 'Reyes',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'consent_given' => true,
            'device_fingerprint' => self::DEVICE,
            'birth_date' => '1995-08-21',
            'sex' => 'FEMALE',
            'email' => 'Ana.Reyes@Example.com',
            'address_street' => '12 Rizal St.',
            'address_barangay' => 'Poblacion',
            'address_city' => 'Lipa City',
            'emergency_contact_name' => 'Rosa Reyes',
            'emergency_contact_relationship' => 'Mother',
            'emergency_contact_phone' => '+639181119999',
            ...$overrides,
        ];
    }

    private function driverPayload(array $overrides = []): array
    {
        return [
            ...array_diff_key($this->passengerPayload(['first_name' => 'Ben', 'middle_name' => null, 'last_name' => 'Cruz']), array_flip([
                'birth_date', 'sex', 'email', 'address_street', 'address_barangay', 'address_city',
                'emergency_contact_name', 'emergency_contact_relationship', 'emergency_contact_phone',
            ])),
            'license_number' => 'N01-23-456789',
            'license_expiration_date' => now()->addYear()->toDateString(),
            ...$overrides,
        ];
    }

    private function makeUser(UserRole $role, string $phone, ?string $device = null): User
    {
        return User::create([
            'full_name' => 'Existing '.$role->value, 'phone_number' => $phone, 'password' => Hash::make(self::PASSWORD),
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
        $this->assertSame(['Ana', 'Santos', 'Reyes', 'Ana Santos Reyes'], [$user->first_name, $user->middle_name, $user->last_name, $user->full_name]);
        $this->assertSame(['1995-08-21', 'FEMALE', 'ana.reyes@example.com'], [$user->birth_date->toDateString(), $user->sex, $user->email]);
        $this->assertSame(['12 Rizal St.', 'Poblacion', 'Lipa City'], [$user->passengerProfile->address_street, $user->passengerProfile->address_barangay, $user->passengerProfile->address_city]);
        $this->assertDatabaseHas('user_emergency_contacts', ['user_id' => $user->id, 'contact_name' => 'Rosa Reyes', 'relationship' => 'Mother', 'contact_phone' => '+639181119999']);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertDatabaseHas('user_trusted_devices', ['user_id' => $user->id, 'device_fingerprint' => self::DEVICE]);
        $this->assertDatabaseHas('user_consents', [
            'user_id' => $user->id, 'consent_type' => 'PRIVACY_POLICY', 'ip_address' => '127.0.0.1', 'user_agent' => 'iTrike/1.0 test',
        ]);
        $this->assertDatabaseHas('user_consents', ['user_id' => $user->id, 'consent_type' => 'TERMS_OF_SERVICE', 'policy_version' => '1.0']);

        $this->withToken($res->json('token'))->getJson('/api/v1/auth/me')
            ->assertOk()->assertJsonPath('phone_number', self::PHONES[0])->assertJsonPath('passenger_profile.kyc_tier', 'TIER_1_BASIC')
            ->assertJsonPath('first_name', 'Ana')->assertJsonPath('last_name', 'Reyes')->assertJsonPath('town', null);
    }

    public function test_sign_up_needs_a_strong_password_typed_twice(): void
    {
        $this->issueOtp(self::PHONES[0]);
        $post = fn (array $o) => $this->postJson('/api/v1/auth/register-passenger', $this->passengerPayload($o));

        foreach (['Sh0rt!', 'alllowercase1!', 'ALLUPPERCASE1!', 'NoNumbers!!', 'NoSymbols123'] as $weak) {
            $post(['password' => $weak, 'password_confirmation' => $weak])->assertStatus(422)->assertJsonValidationErrors('password');
        }
        $post(['password_confirmation' => 'Tricycle#2027'])->assertStatus(422)->assertJsonPath('errors.password.0', 'The two passwords do not match.');
        $post(['password' => null, 'password_confirmation' => null])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_sign_up_checks_names_and_passenger_details(): void
    {
        $this->issueOtp(self::PHONES[0]);
        $post = fn (array $o) => $this->postJson('/api/v1/auth/register-passenger', $this->passengerPayload($o));

        $post(['first_name' => 'Ana2'])->assertStatus(422)->assertJsonPath('errors.first_name.0', 'Use letters only in your first name.');
        $post(['last_name' => ''])->assertStatus(422)->assertJsonValidationErrors('last_name');
        $post(['birth_date' => now()->addDay()->toDateString()])->assertStatus(422)->assertJsonPath('errors.birth_date.0', 'Your birthday must be in the past.');
        $post(['sex' => 'OTHER'])->assertStatus(422)->assertJsonValidationErrors('sex');
        $post(['email' => 'not-an-email'])->assertStatus(422)->assertJsonValidationErrors('email');
        $post(['address_barangay' => ''])->assertStatus(422)->assertJsonValidationErrors('address_barangay');
        $post(['emergency_contact_phone' => self::PHONES[0]])->assertStatus(422)->assertJsonPath('errors.emergency_contact_phone.0', 'Add someone else\'s number, not your own.');
        $post(['emergency_contact_relationship' => ''])->assertStatus(422)->assertJsonValidationErrors('emergency_contact_relationship');
        $this->assertDatabaseCount('users', 0);

        // Middle name, street and email are optional; names with Ñ, periods and hyphens are fine.
        $post(['first_name' => '  Ma.  Niña ', 'middle_name' => null, 'last_name' => 'Dela Cruz-Peña', 'email' => null, 'address_street' => null])->assertCreated();
        $user = User::where('phone_number', self::PHONES[0])->firstOrFail();
        $this->assertSame(['Ma. Niña', null, 'Dela Cruz-Peña', 'Ma. Niña Dela Cruz-Peña'], [$user->first_name, $user->middle_name, $user->last_name, $user->full_name]);
    }

    public function test_password_sign_in_on_a_new_phone_needs_a_texted_code(): void
    {
        $this->issueOtp(self::PHONES[0]);
        $this->postJson('/api/v1/auth/register-passenger', $this->passengerPayload())->assertCreated();
        $login = fn (string $device, array $extra = []) => $this->withHeader('X-Device-Fingerprint', $device)
            ->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'password' => self::PASSWORD, 'app' => 'customer', ...$extra]);

        // The sign-up phone goes straight in.
        $login(self::DEVICE)->assertOk()->assertJsonStructure(['token']);

        // A new phone gets a texted code first, and no token.
        $this->forgetOtpKeys();
        $login('ios:iPhone 15:new')->assertStatus(202)->assertJsonPath('otp_required', true)
            ->assertJsonPath('phone_hint', '+63 918 ••• 0001')->assertJsonPath('mock_code', '123456')->assertJsonMissingPath('token');
        $login('ios:iPhone 15:new', ['device_code' => '000000'])->assertStatus(422)->assertJsonValidationErrors('device_code');
        $login('ios:iPhone 15:new', ['device_code' => '123456'])->assertOk()->assertJsonStructure(['token']);

        // Trusted from then on; a wrong password never sends a code.
        $login('ios:iPhone 15:new')->assertOk();
        $this->withHeader('X-Device-Fingerprint', 'web:other')->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'password' => 'Wrong#Pass1', 'app' => 'customer'])
            ->assertStatus(422)->assertJsonMissingPath('otp_required');

        // Signing in with a texted code trusts that phone too.
        $this->forgetOtpKeys();
        $this->issueOtp(self::PHONES[0]);
        $this->withHeader('X-Device-Fingerprint', 'web:third')->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'otp' => '123456', 'app' => 'customer'])->assertOk();
        $login('web:third')->assertOk();
        $this->assertSame(3, UserTrustedDevice::where('user_id', User::where('phone_number', self::PHONES[0])->value('id'))->count());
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

    public function test_sign_up_does_not_reveal_a_registered_number_without_a_valid_code(): void
    {
        $this->makeUser(UserRole::PASSENGER, self::PHONES[0]);
        $this->makeUser(UserRole::DRIVER, self::PHONES[1]);

        // No code sent, or a wrong code: a registered number looks the same as a new one.
        $this->postJson('/api/v1/auth/register-passenger', $this->passengerPayload(['otp' => '000000']))
            ->assertStatus(422)->assertJsonValidationErrors('otp')->assertJsonMissingValidationErrors('phone_number');
        $this->postJson('/api/v1/auth/register-driver', $this->driverPayload(['phone_number' => self::PHONES[1], 'otp' => '000000']))
            ->assertStatus(422)->assertJsonValidationErrors('otp')->assertJsonMissingValidationErrors('phone_number');

        $this->assertDatabaseCount('users', 2);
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
        $this->assertDatabaseCount('user_consents', 2);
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

    public function test_driver_sign_up_does_not_reveal_a_license_without_a_valid_code(): void
    {
        $other = $this->makeUser(UserRole::DRIVER, self::PHONES[1]);
        DriverProfile::create(['user_id' => $other->id, 'license_number' => 'N01-23-456789']);
        IdentityBlacklist::create([
            'license_number_hash' => IdentityBlacklist::hashIdentifier('N99-99-999999'), 'reason' => 'Fraud', 'blacklisted_by' => $other->id,
        ]);
        $this->issueOtp(self::PHONES[0]);

        // Wrong code: a registered, a blacklisted and an unknown license all get the same answer.
        $answers = array_map(fn (string $license) => $this->postJson('/api/v1/auth/register-driver', $this->driverPayload(['license_number' => $license, 'otp' => '000000']))
            ->assertStatus(422)->assertJsonValidationErrors('otp')->json(), ['N01-23-456789', 'N99-99-999999', 'N55-55-555555']);
        $this->assertSame($answers[2], $answers[0]);
        $this->assertSame($answers[2], $answers[1]);

        // A valid code buys one license answer, then it is used up.
        $this->postJson('/api/v1/auth/register-driver', $this->driverPayload())
            ->assertStatus(422)->assertJsonValidationErrors('license_number');
        $this->postJson('/api/v1/auth/register-driver', $this->driverPayload(['license_number' => 'N99-99-999999']))
            ->assertStatus(422)->assertJsonValidationErrors('otp');
    }

    // --- Sign-in, profile, FCM, sign-out --------------------------------------------------

    public function test_login_with_otp_or_password_and_app_role_check(): void
    {
        $this->makeUser(UserRole::DRIVER, self::PHONES[0], self::DEVICE);
        $this->makeUser(UserRole::ADMIN, self::PHONES[1]);
        $this->withHeader('X-Device-Fingerprint', self::DEVICE);

        $this->issueOtp(self::PHONES[0]);
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'otp' => '123456', 'app' => 'rider'])
            ->assertOk()->assertJsonPath('user.role', 'DRIVER');
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'otp' => '123456'])
            ->assertStatus(422); // the code was used

        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'password' => self::PASSWORD])->assertOk();
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'password' => 'wrong'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'password' => self::PASSWORD, 'app' => 'customer'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[1], 'password' => self::PASSWORD])->assertStatus(422);

        // TODA presidents sign in only when they ask for the toda app.
        $this->makeUser(UserRole::TODA_PRESIDENT, self::PHONES[2]);
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[2], 'password' => self::PASSWORD])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[2], 'password' => self::PASSWORD, 'app' => 'toda'])
            ->assertStatus(202)->assertJsonPath('otp_required', true);
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[2], 'password' => self::PASSWORD, 'app' => 'toda', 'device_code' => OtpService::MOCK_CODE])
            ->assertOk()->assertJsonPath('user.role', 'TODA_PRESIDENT');
        $this->postJson('/api/v1/auth/login', ['phone_number' => self::PHONES[0], 'password' => self::PASSWORD, 'app' => 'toda'])->assertStatus(422);
    }

    public function test_staff_api_sign_in_needs_password_and_texted_code(): void
    {
        foreach ([[UserRole::ADMIN, 'admin', self::PHONES[2]], [UserRole::TODA_PRESIDENT, 'toda', self::PHONES[3]]] as [$role, $app, $phone]) {
            $this->makeUser($role, $phone, self::DEVICE);
            $login = fn (array $extra) => $this->postJson('/api/v1/auth/login', ['phone_number' => $phone, 'app' => $app, 'device_fingerprint' => self::DEVICE] + $extra);

            // A texted code alone is refused, even a valid one.
            $this->issueOtp($phone);
            $login(['otp' => OtpService::MOCK_CODE])->assertStatus(422)->assertJsonValidationErrors('password')->assertJsonMissingPath('token');

            // The password alone only asks for the code, even on the device the account last used.
            $login(['password' => self::PASSWORD])->assertStatus(202)->assertJsonPath('otp_required', true)->assertJsonMissingPath('token');
            $login(['password' => self::PASSWORD, 'device_code' => '000000'])->assertStatus(422)->assertJsonMissingPath('token');

            // Both factors sign in.
            $this->issueOtp($phone);
            $login(['password' => self::PASSWORD, 'device_code' => OtpService::MOCK_CODE])->assertOk()->assertJsonStructure(['token'])->assertJsonPath('user.role', $role->value);
            $this->assertDatabaseMissing('user_trusted_devices', ['user_id' => User::where('phone_number', $phone)->value('id')]);
        }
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
            ->assertJsonPath('town', $toda->lgu_municipality)
            ->assertJsonPath('active_vehicle', null);

        $this->withToken($token)->postJson('/api/v1/auth/fcm-token', ['fcm_token' => 'fcm-abc'])->assertOk();
        $this->assertSame('fcm-abc', $driver->fresh()->fcm_token);

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertNull($driver->fresh()->fcm_token);   // no more pushes to this phone
    }

    public function test_logout_from_an_app_without_push_or_from_an_old_phone(): void
    {
        $passenger = $this->makeUser(UserRole::PASSENGER, self::PHONES[0]);
        $passenger->update(['fcm_token' => 'new-phone']);

        // An app with no token sends null: still signed out.
        $this->withToken($passenger->createToken('a')->plainTextToken)->postJson('/api/v1/auth/logout', ['fcm_token' => null])->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertNull($passenger->fresh()->fcm_token);

        // The old phone signing out leaves the phone the account moved to alone.
        $this->app['auth']->forgetGuards(); // a new request, as from another phone
        $passenger->refresh()->update(['fcm_token' => 'new-phone']);
        $this->withToken($passenger->createToken('b')->plainTextToken)->postJson('/api/v1/auth/logout', ['fcm_token' => 'old-phone'])->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertSame('new-phone', $passenger->fresh()->fcm_token);
    }
}
