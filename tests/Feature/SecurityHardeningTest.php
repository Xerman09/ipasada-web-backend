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

    public function test_load_test_accounts_are_removed_afterwards_and_real_ones_are_never_touched(): void
    {
        $file = 'storage/framework/testing/loadtest-tokens.txt';
        $this->artisan("itrike:loadtest:tokens 2 --file={$file}")->assertSuccessful();
        $this->assertCount(2, file(base_path($file), FILE_SKIP_EMPTY_LINES));

        $this->artisan("itrike:loadtest:cleanup --file={$file}")->assertSuccessful();
        $this->assertSame(0, User::where('full_name', 'like', 'Load Test %')->count());
        $this->assertFileDoesNotExist(base_path($file));

        // Runs again after a clean-up, reusing the removed accounts.
        $this->artisan("itrike:loadtest:tokens 2 --file={$file}")->assertSuccessful();
        $this->assertSame(2, User::where('full_name', 'like', 'Load Test %')->count());
        $this->artisan("itrike:loadtest:cleanup --file={$file}")->assertSuccessful();

        // 0999 is a real prefix: a real account on a load test number stops the command.
        $real = User::create(['full_name' => 'Real Person', 'phone_number' => '+639990000003', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        $this->artisan("itrike:loadtest:tokens 3 --file={$file}")->assertFailed();
        $this->assertSame(0, $real->tokens()->count());
        $this->assertSame(0, User::where('full_name', 'like', 'Load Test %')->count(), 'nothing was made');
        $this->artisan("itrike:loadtest:cleanup --file={$file}")->assertSuccessful();
        $this->assertNotNull(User::find($real->id));
    }

    public function test_the_portal_sends_a_content_security_policy_and_loads_nothing_from_outside(): void
    {
        $this->withoutVite();
        $res = $this->get('/login')->assertOk();
        $csp = $res->headers->get('Content-Security-Policy');
        foreach (["default-src 'self'", "object-src 'none'", "form-action 'self'", "frame-ancestors 'self'", "font-src 'self' data:"] as $rule) {
            $this->assertStringContainsString($rule, $csp);
        }
        $this->assertStringNotContainsString('unpkg.com', $csp);
        // Phase 31.6: no scripts from strings or attributes (Alpine's CSP build, data-* actions).
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("script-src-attr 'none'", $csp);
        $this->assertStringNotContainsString("'unsafe-eval'", $csp);
        $this->assertStringNotContainsString("'unsafe-inline'", str_replace("style-src 'self' 'unsafe-inline'", '', $csp));
        $this->assertStringNotContainsString('googleapis', $res->getContent());
        $this->assertStringNotContainsString('unpkg.com', $res->getContent());

        $this->assertSame(0, preg_match('/\son[a-z]+="|javascript:|@js\(/', implode('', array_map('file_get_contents', glob(resource_path('views/{,*/,*/*/,*/*/*/}*.blade.php'), GLOB_BRACE)))),
            'views use data-confirm, data-print and data-autosubmit, not inline handlers or javascript: links');

        config(['operations.csp' => 'report']);
        $this->get('/login')->assertHeaderMissing('Content-Security-Policy')->assertHeader('Content-Security-Policy-Report-Only');
        config(['operations.csp' => 'off']);
        $this->get('/login')->assertHeaderMissing('Content-Security-Policy')->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }
}
