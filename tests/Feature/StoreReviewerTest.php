<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverProfile;
use App\Models\SystemActivityLog;
use App\Models\User;
use App\Models\UserTrustedDevice;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** Phase 41: store reviewer accounts sign in on a new phone without the texted code. */
class StoreReviewerTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Reviewer#2026';

    private const NEW_DEVICE = 'ios:iPhone 16:store-review';

    /** @var list<string> */
    private array $phones = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
    }

    protected function tearDown(): void
    {
        foreach ($this->phones as $p) {
            Redis::del("otp:{$p}", "otp:attempts:{$p}", "otp:throttle:phone:{$p}");
        }
        Redis::del('otp:throttle:ip:127.0.0.1');
        parent::tearDown();
    }

    private function appUser(UserRole $role, bool $reviewer = false): User
    {
        $user = User::factory()->role($role)->create(['password' => self::PASSWORD]);
        $user->forceFill(['is_store_reviewer' => $reviewer])->save();
        $this->phones[] = $user->phone_number;
        Redis::del("otp:{$user->phone_number}", "otp:attempts:{$user->phone_number}", "otp:throttle:phone:{$user->phone_number}");

        return $user;
    }

    private function login(User $user, string $app, string $password = self::PASSWORD)
    {
        return $this->withHeader('X-Device-Fingerprint', self::NEW_DEVICE)
            ->postJson('/api/v1/auth/login', ['phone_number' => $user->phone_number, 'password' => $password, 'app' => $app]);
    }

    public function test_a_store_reviewer_signs_in_on_a_new_phone_without_a_code(): void
    {
        foreach ([[UserRole::PASSENGER, 'customer'], [UserRole::DRIVER, 'rider']] as [$role, $app]) {
            $reviewer = $this->appUser($role, reviewer: true);

            $this->login($reviewer, $app)->assertOk()->assertJsonStructure(['token'])->assertJsonMissingPath('otp_required');

            // The phone is trusted as usual, and the sign-in is in the audit trail.
            $this->assertTrue(UserTrustedDevice::where('user_id', $reviewer->id)->where('device_fingerprint', self::NEW_DEVICE)->exists());
            $log = SystemActivityLog::where('action', 'store_reviewer_signed_in')->where('model_id', $reviewer->id)->sole();
            $this->assertSame(['app' => $app, 'with_otp' => false, 'skipped_device_code' => true], $log->new_values);
        }
    }

    public function test_a_normal_account_still_needs_the_texted_code(): void
    {
        $user = $this->appUser(UserRole::PASSENGER);

        $this->login($user, 'customer')->assertStatus(202)->assertJsonPath('otp_required', true)->assertJsonMissingPath('token');
        $this->assertFalse(UserTrustedDevice::where('user_id', $user->id)->exists());
        $this->assertFalse(SystemActivityLog::where('action', 'store_reviewer_signed_in')->exists());
    }

    public function test_a_store_reviewer_with_a_wrong_password_is_refused(): void
    {
        $reviewer = $this->appUser(UserRole::PASSENGER, reviewer: true);

        $this->login($reviewer, 'customer', 'Wrong#Pass1')->assertStatus(422)
            ->assertJsonValidationErrors('phone_number')->assertJsonMissingPath('token')->assertJsonMissingPath('otp_required');
        $this->assertFalse(UserTrustedDevice::where('user_id', $reviewer->id)->exists());
    }

    public function test_a_store_reviewer_still_only_signs_in_to_its_own_app(): void
    {
        $reviewer = $this->appUser(UserRole::PASSENGER, reviewer: true);

        $this->login($reviewer, 'rider')->assertStatus(422)->assertJsonPath('errors.phone_number.0', 'This account cannot sign in to this app.');
    }

    public function test_an_admin_turns_the_flag_on_and_off_for_drivers_and_passengers(): void
    {
        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $passenger = $this->appUser(UserRole::PASSENGER);
        $driver = $this->appUser(UserRole::DRIVER);
        $profile = DriverProfile::create(['user_id' => $driver->id, 'license_number' => 'LREVIEW1', 'verification_status' => 'APPROVED']);
        $this->actingAs($admin);

        $this->get(route('admin.passengers.show', $passenger))->assertOk()->assertSee('Store reviewer: signs in without the texted code');
        $this->get(route('admin.drivers.show', $profile))->assertOk()->assertSee('Store reviewer: signs in without the texted code');

        foreach ([$passenger, $driver] as $user) {
            $this->post(route('admin.users.store-reviewer', $user), ['enabled' => 1])->assertRedirect()->assertSessionHas('status');
            $this->assertTrue($user->fresh()->is_store_reviewer);
            $this->assertTrue(SystemActivityLog::where('action', 'store_reviewer_flagged')->where('model_id', $user->id)->exists());

            $this->post(route('admin.users.store-reviewer', $user), ['enabled' => 0])->assertRedirect();
            $this->assertFalse($user->fresh()->is_store_reviewer);
            $this->assertTrue(SystemActivityLog::where('action', 'store_reviewer_unflagged')->where('model_id', $user->id)->exists());
        }

        // A general admin (no staff role) may too.
        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create(['staff_role' => null]));
        $this->post(route('admin.users.store-reviewer', $passenger), ['enabled' => 1])->assertRedirect();
        $this->assertTrue($passenger->fresh()->is_store_reviewer);
    }

    public function test_only_driver_and_passenger_accounts_can_be_flagged(): void
    {
        $this->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create());

        foreach ([UserRole::SUPER_ADMIN, UserRole::ADMIN, UserRole::TODA_PRESIDENT, UserRole::TODA_DISPATCHER, UserRole::LGU] as $role) {
            $target = User::factory()->role($role)->create();
            $this->post(route('admin.users.store-reviewer', $target), ['enabled' => 1])->assertForbidden();
            $this->assertFalse((bool) $target->fresh()->is_store_reviewer);
        }
    }

    public function test_staff_role_admins_cannot_flag_accounts_or_see_the_switch(): void
    {
        $passenger = $this->appUser(UserRole::PASSENGER);

        foreach (['SUPPORT', 'FINANCE'] as $staffRole) {
            $this->actingAs(User::factory()->role(UserRole::ADMIN)->create(['staff_role' => $staffRole]));
            $this->get(route('admin.passengers.show', $passenger))->assertOk()->assertDontSee('Store reviewer: signs in without the texted code');
            $this->post(route('admin.users.store-reviewer', $passenger), ['enabled' => 1])->assertForbidden();
        }
        $this->assertFalse($passenger->fresh()->is_store_reviewer);

        // Nor can a driver or passenger app account reach the portal.
        $this->actingAs($this->appUser(UserRole::DRIVER));
        $this->post(route('admin.users.store-reviewer', $passenger), ['enabled' => 1])->assertForbidden();
        $this->assertFalse($passenger->fresh()->is_store_reviewer);
    }
}
