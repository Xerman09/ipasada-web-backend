<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\OtpService;
use App\Support\StaffAccess;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** Phase 8: staff roles limit admin pages; portal sign-in needs a texted code. */
class AdminSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
    }

    private function staff(?string $staffRole, UserRole $role = UserRole::ADMIN): User
    {
        return User::factory()->role($role)->create(['staff_role' => $staffRole, 'password' => 'Secret12345']);
    }

    private function clearOtp(User $user): void
    {
        Redis::del("otp:{$user->phone_number}", "otp:attempts:{$user->phone_number}", "otp:throttle:phone:{$user->phone_number}");
    }

    public function test_each_staff_role_opens_only_its_pages(): void
    {
        $pages = [
            'SUPPORT' => ['/admin/support', '/admin/lost-items', '/admin/passengers', '/admin/rides', '/admin/sos'],
            'FINANCE' => ['/admin/earnings', '/admin/reports/service', '/admin/fare-changes', '/admin/adjustments', '/admin/rides', '/admin/passengers'],
            'COMPLIANCE' => ['/admin/drivers', '/admin/renewals', '/admin/discounts', '/admin/fraud', '/admin/audit', '/admin/todas', '/admin/rides'],
            'MARKETING' => ['/admin/ads', '/admin/ads/advertisers', '/admin/ads/create'],
        ];
        $superOnly = ['/admin/users', '/admin/config', '/admin/releases'];

        foreach ($pages as $role => $allowed) {
            $this->actingAs($this->staff($role));
            foreach ($allowed as $url) {
                $this->get($url)->assertOk();
            }
            foreach (array_diff(array_merge(...array_values($pages)), $allowed) as $url) {
                $this->get($url)->assertForbidden();
            }
            foreach ($superOnly as $url) {
                $this->get($url)->assertForbidden();
            }
            $this->get('/dashboard')->assertOk()->assertSee(StaffAccess::ROLES[$role]);
        }

        // Menu shows only allowed pages.
        $this->actingAs($this->staff('SUPPORT'))->get('/admin/support')
            ->assertSee('Support inbox')->assertDontSee('Fraud flags')->assertDontSee('Adjustments and refunds');
        // A support agent may look at rides but not refund them.
        $this->assertFalse(StaffAccess::allows(auth()->user(), 'admin.rides.refund'));
        $this->assertTrue(StaffAccess::allows($this->staff('FINANCE'), 'admin.rides.refund'));

        // General admins and super admins keep every page.
        foreach ([$this->staff(null), $this->staff(null, UserRole::SUPER_ADMIN)] as $user) {
            $this->actingAs($user);
            foreach ([...array_merge(...array_values($pages)), '/admin/users', '/admin/config', '/admin/releases'] as $url) {
                $this->get($url)->assertOk();
            }
        }
    }

    public function test_only_a_super_admin_sets_staff_roles_or_edits_admins(): void
    {
        $super = $this->staff(null, UserRole::SUPER_ADMIN);
        $this->actingAs($super)->post('/admin/users', [
            'full_name' => 'Fe Finance', 'phone_number' => '+639170000555', 'role' => 'ADMIN', 'staff_role' => 'FINANCE',
            'password' => 'Secret12345', 'password_confirmation' => 'Secret12345',
        ])->assertRedirect();
        $fe = User::where('phone_number', '+639170000555')->sole();
        $this->assertSame('FINANCE', $fe->staff_role);

        // A president never keeps a staff role.
        $this->put("/admin/users/{$fe->id}", ['full_name' => 'Fe', 'phone_number' => $fe->phone_number, 'role' => 'TODA_PRESIDENT', 'staff_role' => 'FINANCE', 'is_active' => 1]);
        $this->assertNull($fe->fresh()->staff_role);

        // A general admin cannot touch admin accounts or set staff roles.
        $general = $this->staff(null);
        $other = $this->staff('SUPPORT');
        $this->actingAs($general)->get("/admin/users/{$other->id}/edit")->assertForbidden();
        $this->put("/admin/users/{$other->id}", ['full_name' => 'X', 'phone_number' => $other->phone_number, 'role' => 'TODA_PRESIDENT'])->assertForbidden();
        $this->post('/admin/users', ['full_name' => 'Pres', 'phone_number' => '+639170000556', 'role' => 'TODA_PRESIDENT', 'staff_role' => 'FINANCE',
            'password' => 'Secret12345', 'password_confirmation' => 'Secret12345'])->assertRedirect();
        $this->assertNull(User::where('phone_number', '+639170000556')->value('staff_role'));
    }

    public function test_portal_sign_in_needs_the_texted_code(): void
    {
        $admin = $this->staff(null);
        $this->clearOtp($admin);

        $this->get('/login/verify')->assertRedirect('/login');
        $this->post('/login', ['phone_number' => $admin->phone_number, 'password' => 'wrong-password'])->assertSessionHasErrors('phone_number');
        $this->assertNull(session('login.pending'));

        $this->post('/login', ['phone_number' => $admin->phone_number, 'password' => 'Secret12345'])->assertRedirect('/login/verify');
        $this->assertGuest();
        $this->get('/login/verify')->assertOk()->assertSee('Enter the code we texted you')->assertSee(substr($admin->phone_number, -4))
            ->assertDontSee($admin->phone_number);
        $this->get('/dashboard')->assertRedirect('/login');

        $this->post('/login/verify', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->post('/login/verify', ['code' => OtpService::MOCK_CODE])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin);
        $this->assertNull(session('login.pending'));
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'portal_login', 'user_id' => $admin->id]);
    }

    public function test_the_code_step_expires_and_drivers_never_reach_it(): void
    {
        $admin = $this->staff(null);
        $this->clearOtp($admin);
        $this->post('/login', ['phone_number' => $admin->phone_number, 'password' => 'Secret12345']);
        $this->travel(11)->minutes();
        $this->post('/login/verify', ['code' => OtpService::MOCK_CODE])->assertRedirect('/login');
        $this->assertGuest();

        $driver = User::factory()->role(UserRole::DRIVER)->create(['password' => 'Secret12345']);
        $this->post('/login', ['phone_number' => $driver->phone_number, 'password' => 'Secret12345'])->assertSessionHasErrors('phone_number');
        $this->assertNull(session('login.pending'));
    }
}
