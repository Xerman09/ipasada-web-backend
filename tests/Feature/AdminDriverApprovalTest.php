<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\Toda;
use App\Models\User;
use App\Services\DriverApprovalService;
use App\Services\OtpService;
use App\Services\PushNotificationService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class AdminDriverApprovalTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Toda $toda;

    private User $admin;

    /** @var list<array{0: string, 1: string}> title, body */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->toda = Toda::firstOrFail();
        // The real vault disk (signed, expiring links) pointed at a throwaway folder.
        config(['filesystems.disks.private_vault.root' => self::vaultRoot()]);
        Storage::forgetDisk('private_vault');
        $this->admin = $this->user(UserRole::ADMIN);

        $push = Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('send')->andReturnUsing(function (User $u, string $title, string $body) {
            $this->pushes[] = [$title, $body];

            return true;
        });
        $this->app->instance(PushNotificationService::class, $push);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(self::vaultRoot());
        parent::tearDown();
    }

    private static function vaultRoot(): string
    {
        return storage_path('framework/testing/vault');
    }

    private function user(UserRole $role): User
    {
        return User::create([
            'full_name' => $role->value.' '.++$this->n, 'phone_number' => '+6391300000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => $role,
        ]);
    }

    private function endorsedDriver(string $status = 'ENDORSED_BY_TODA', bool $licenseVerified = true): User
    {
        $driver = $this->user(UserRole::DRIVER);
        DriverProfile::create(['user_id' => $driver->id, 'license_number' => 'L'.$this->n, 'verification_status' => $status]);
        DriverTodaMembership::create(['driver_id' => $driver->id, 'toda_id' => $this->toda->id, 'body_number' => 'B'.$this->n, 'is_active' => true, 'endorsed_at' => now()]);
        DriverDocument::create(['driver_id' => $driver->id, 'document_type' => 'LTO_LICENSE', 'file_path' => "drivers/{$driver->id}/license.jpg",
            'expiration_date' => now()->addYear(), 'is_verified' => $licenseVerified, 'verified_by' => $licenseVerified ? $this->admin->id : null]);

        return $driver;
    }

    private function document(User $driver): DriverDocument
    {
        $path = "drivers/{$driver->id}/".hash('sha256', 'x'.$this->n).'.jpg';
        Storage::disk('private_vault')->put($path, 'image-bytes');

        return DriverDocument::create(['driver_id' => $driver->id, 'document_type' => 'NBI_CLEARANCE', 'file_path' => $path, 'expiration_date' => now()->addYear()]);
    }

    private function asAdmin(): static
    {
        return $this->actingAs($this->admin, 'sanctum');
    }

    public function test_approve_sets_approved_opens_a_zero_wallet_and_notifies(): void
    {
        $driver = $this->endorsedDriver();

        $this->asAdmin()->postJson("/api/v1/admin/drivers/{$driver->id}/approve")
            ->assertOk()->assertJsonPath('verification_status', 'APPROVED')->assertJsonPath('wallet_balance', 0);

        $this->assertSame('APPROVED', $driver->driverProfile->fresh()->verification_status);
        $this->assertNotNull(DriverTodaMembership::where('driver_id', $driver->id)->value('approved_at'));
        $wallet = DriverWallet::where('driver_id', $driver->id)->firstOrFail();
        $this->assertEquals(0.00, $wallet->balance);
        $this->assertSame([['Welcome to iTrike', 'Your driver account is fully approved!']], $this->pushes);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'driver_approved', 'user_id' => $this->admin->id]);

        $this->postJson("/api/v1/admin/drivers/{$driver->id}/approve")->assertStatus(409);
    }

    public function test_approval_needs_a_verified_license_photo(): void
    {
        $driver = $this->endorsedDriver(licenseVerified: false);

        $this->asAdmin()->postJson("/api/v1/admin/drivers/{$driver->id}/approve")
            ->assertStatus(409)->assertJsonPath('message', DriverApprovalService::NEEDS_VERIFIED_LICENSE);
        $this->assertSame('ENDORSED_BY_TODA', $driver->driverProfile->fresh()->verification_status);
        $this->assertNull(DriverWallet::where('driver_id', $driver->id)->first());

        // The portal hides the button, explains why, and refuses a forced post.
        $profile = $driver->driverProfile;
        $this->withoutVite()->actingAs($this->admin)->get("/admin/drivers/{$profile->id}")
            ->assertOk()->assertDontSee('Approve driver')->assertSee('Verify the driver&#039;s LTO license photo first.', false);
        $this->post("/admin/drivers/{$profile->id}/approve")->assertSessionHasErrors(['driver' => DriverApprovalService::NEEDS_VERIFIED_LICENSE]);
        $this->assertSame('ENDORSED_BY_TODA', $profile->fresh()->verification_status);

        // Once the photo is verified, approval goes through.
        DriverDocument::where('driver_id', $driver->id)->update(['is_verified' => true, 'verified_by' => $this->admin->id]);
        $this->get("/admin/drivers/{$profile->id}")->assertSee('Approve driver');
        $this->post("/admin/drivers/{$profile->id}/approve")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('APPROVED', $profile->fresh()->verification_status);
    }

    public function test_reinstated_driver_keeps_their_wallet_balance(): void
    {
        $driver = $this->endorsedDriver('SUSPENDED');
        DriverWallet::create(['driver_id' => $driver->id, 'balance' => 85.50]);

        $this->asAdmin()->postJson("/api/v1/admin/drivers/{$driver->id}/approve")->assertOk()->assertJsonPath('wallet_balance', 85.5);
        $this->assertSame(1, DriverWallet::where('driver_id', $driver->id)->count());
    }

    public function test_only_endorsed_applications_can_be_approved(): void
    {
        $submitted = $this->endorsedDriver('SUBMITTED');
        $this->asAdmin()->postJson("/api/v1/admin/drivers/{$submitted->id}/approve")
            ->assertStatus(409)->assertJsonPath('message', 'Only drivers endorsed by their TODA can be approved.');
        $this->assertDatabaseCount('driver_wallets', 0);
    }

    public function test_reject_logs_the_reason_and_sends_it_back_to_the_toda(): void
    {
        $driver = $this->endorsedDriver();

        $this->asAdmin()->postJson("/api/v1/admin/drivers/{$driver->id}/reject", ['reason' => 'short'])->assertStatus(422)->assertJsonValidationErrors('reason');

        $reason = 'Your OR/CR plate does not match the registered tricycle.';
        $this->postJson("/api/v1/admin/drivers/{$driver->id}/reject", ['reason' => $reason])->assertOk()->assertJsonPath('verification_status', 'REJECTED');

        $profile = $driver->driverProfile->fresh();
        $this->assertSame('REJECTED', $profile->verification_status);
        $this->assertSame($reason, $profile->rejection_reason);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'driver_rejected', 'user_id' => $this->admin->id, 'model_id' => $profile->id]);

        // The endorsement is withdrawn, so the TODA reviews the fixed application again.
        $membership = DriverTodaMembership::where('driver_id', $driver->id)->first();
        $this->assertFalse($membership->is_active);
        $this->assertNull($membership->endorsed_at);
        $this->assertSame([['Your application needs changes', $reason]], $this->pushes);

        $approved = $this->endorsedDriver('APPROVED');
        $this->postJson("/api/v1/admin/drivers/{$approved->id}/reject", ['reason' => $reason])->assertStatus(409);
    }

    public function test_document_link_lasts_300_seconds_and_the_view_is_logged(): void
    {
        $driver = $this->endorsedDriver();
        $doc = $this->document($driver);

        $this->freezeTime();
        $res = $this->asAdmin()->getJson("/api/v1/admin/drivers/{$driver->id}/documents/{$doc->id}")
            ->assertOk()->assertJsonPath('expires_in', 300)->assertJsonPath('expires_at', now()->addSeconds(300)->toIso8601String());

        $url = $res->json('url');
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringContainsString('expires='.now()->addSeconds(300)->getTimestamp(), $url);

        $this->assertDatabaseHas('system_activity_logs', [
            'action' => 'driver_document_viewed', 'user_id' => $this->admin->id, 'model_id' => $doc->id,
        ]);
    }

    public function test_document_must_belong_to_the_driver_and_the_admin_sees_ids_not_paths(): void
    {
        $driver = $this->endorsedDriver();
        $other = $this->endorsedDriver();
        $doc = $this->document($other);

        $this->asAdmin()->getJson("/api/v1/admin/drivers/{$driver->id}/documents/{$doc->id}")->assertNotFound();
        $this->assertDatabaseMissing('system_activity_logs', ['action' => 'driver_document_viewed']);

        $show = $this->getJson("/api/v1/admin/drivers/{$other->id}")->assertOk();
        $this->assertContains($doc->id, collect($show->json('documents'))->pluck('id')->all());
        $this->assertStringNotContainsString($doc->file_path, $show->getContent());
        $this->getJson('/api/v1/admin/drivers')->assertOk()->assertJsonCount(2);
    }

    public function test_non_admins_are_blocked(): void
    {
        $driver = $this->endorsedDriver();
        $doc = $this->document($driver);

        foreach ([UserRole::TODA_PRESIDENT, UserRole::DRIVER, UserRole::PASSENGER] as $role) {
            $this->actingAs($this->user($role), 'sanctum');
            $this->getJson("/api/v1/admin/drivers/{$driver->id}/documents/{$doc->id}")->assertForbidden();
            $this->postJson("/api/v1/admin/drivers/{$driver->id}/approve")->assertForbidden();
        }
        $this->actingAs($driver, 'sanctum')->postJson("/api/v1/admin/drivers/{$driver->id}/approve")->assertForbidden();
        $this->assertSame('ENDORSED_BY_TODA', $driver->driverProfile->fresh()->verification_status);
    }

    public function test_admins_can_sign_in_to_the_api_only_with_app_admin(): void
    {
        $admin = User::create(['full_name' => 'Ada', 'phone_number' => '+639130000099', 'password' => 'secret-pass', 'role' => UserRole::SUPER_ADMIN]);

        $this->postJson('/api/v1/auth/login', ['phone_number' => $admin->phone_number, 'password' => 'secret-pass'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['phone_number' => $admin->phone_number, 'password' => 'secret-pass', 'app' => 'admin'])
            ->assertStatus(202)->assertJsonPath('otp_required', true);
        $this->postJson('/api/v1/auth/login', ['phone_number' => $admin->phone_number, 'password' => 'secret-pass', 'app' => 'admin', 'device_code' => OtpService::MOCK_CODE])
            ->assertOk()->assertJsonPath('user.role', 'SUPER_ADMIN');
    }
}
