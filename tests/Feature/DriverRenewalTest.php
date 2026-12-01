<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Phase 1: drivers send renewed papers from the app; admins check them in the portal. */
class DriverRenewalTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private_vault');
        $this->pushes = [];
        $push = \Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('send')->andReturnUsing(function ($user, $title) {
            $this->pushes[] = $title;

            return true;
        });
        $this->app->instance(PushNotificationService::class, $push);
    }

    private function driver(string $status = 'APPROVED', string $license = '+1 year', string $mtop = '+1 year', bool $hold = false): User
    {
        $d = User::create(['full_name' => 'Ramon Dizon', 'phone_number' => '+6391300000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'RN'.$this->n, 'license_expiration_date' => now()->modify($license)->toDateString(),
            'verification_status' => $status, 'compliance_hold' => $hold]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => 'P-'.$this->n, 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->modify($mtop)->toDateString(),
            'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n, 'is_active' => true]);

        return $d;
    }

    private function renew(string $type, string $expires, array $extra = [])
    {
        return $this->post('/api/v1/driver/renewals', ['document_type' => $type, 'expiration_date' => $expires, 'file' => UploadedFile::fake()->image('paper.jpg'), ...$extra], ['Accept' => 'application/json']);
    }

    public function test_an_expired_driver_sends_a_renewal_and_approval_lifts_the_hold(): void
    {
        $driver = $this->driver('EXPIRED', license: '-3 days', hold: true);
        $this->actingAs($driver, 'sanctum');
        $newDate = now()->addYears(3)->toDateString();

        $this->renew('LTO_LICENSE', $newDate)->assertCreated()->assertJsonPath('renewal.status', 'PENDING');
        // Not counted yet: the nightly check still sees the old, expired license.
        $this->getJson('/api/v1/driver/renewals')->assertOk()
            ->assertJsonPath('papers.0.document_type', 'LTO_LICENSE')
            ->assertJsonPath('papers.0.expires_on', now()->subDays(3)->toDateString())
            ->assertJsonPath('renewals.0.status', 'PENDING');

        $renewal = DriverDocument::where('is_renewal', true)->firstOrFail();
        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->actingAs($admin)->get('/admin/renewals')->assertOk()->assertSee('Ramon Dizon');
        $this->get("/admin/renewals/{$renewal->id}")->assertOk()->assertSee('Approve renewal');
        $this->post("/admin/renewals/{$renewal->id}/approve")->assertRedirect('/admin/renewals');

        $profile = $driver->driverProfile->fresh();
        $this->assertSame('APPROVED', $profile->verification_status);
        $this->assertFalse((bool) $profile->compliance_hold);
        $this->assertSame($newDate, $profile->license_expiration_date->format('Y-m-d'));
        $this->assertContains('Your renewed driver\'s license is approved', $this->pushes);
    }

    public function test_an_mtop_renewal_updates_the_tricycle_and_a_hold_stays_while_something_else_is_expired(): void
    {
        $driver = $this->driver('EXPIRED', license: '-1 day', mtop: '-1 day', hold: true);
        $this->actingAs($driver, 'sanctum');
        $this->renew('MTOP_FRANCHISE', now()->addYear()->toDateString())->assertCreated();
        $renewal = DriverDocument::firstOrFail();

        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create())->post("/admin/renewals/{$renewal->id}/approve")->assertRedirect();

        $this->assertSame(now()->addYear()->toDateString(), Vehicle::firstOrFail()->mtop_expiration_date->format('Y-m-d'));
        // The license is still expired, so the hold stays.
        $this->assertSame('EXPIRED', $driver->driverProfile->fresh()->verification_status);
    }

    public function test_a_hold_an_admin_set_is_never_lifted_by_a_renewal(): void
    {
        $driver = $this->driver('SUSPENDED', hold: false);
        $this->actingAs($driver, 'sanctum');
        $this->renew('NBI_CLEARANCE', now()->addYear()->toDateString())->assertCreated();

        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create())->post('/admin/renewals/'.DriverDocument::firstOrFail()->id.'/approve')->assertRedirect();
        $this->assertSame('SUSPENDED', $driver->driverProfile->fresh()->verification_status);
    }

    public function test_rejection_keeps_the_reason_and_an_unchecked_renewal_does_not_clear_an_expiry(): void
    {
        $driver = $this->driver('APPROVED', license: '-1 day');
        $this->actingAs($driver, 'sanctum');
        $this->renew('LTO_LICENSE', now()->addYear()->toDateString())->assertCreated();

        // The nightly check ignores the unchecked renewal and puts the driver on hold.
        $this->artisan('itrike:check-expiries')->assertSuccessful();
        $profile = $driver->driverProfile->fresh();
        $this->assertSame('EXPIRED', $profile->verification_status);
        $this->assertTrue((bool) $profile->compliance_hold);

        $renewal = DriverDocument::firstOrFail();
        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $this->actingAs($admin)->post("/admin/renewals/{$renewal->id}/reject", ['reason' => 'short'])->assertSessionHasErrors('reason');
        $this->post("/admin/renewals/{$renewal->id}/reject", ['reason' => 'The photo is blurry, please retake it.'])->assertRedirect();
        $this->post("/admin/renewals/{$renewal->id}/approve")->assertStatus(422);

        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/renewals')
            ->assertJsonPath('renewals.0.status', 'REJECTED')
            ->assertJsonPath('renewals.0.rejection_reason', 'The photo is blurry, please retake it.');
    }

    public function test_uploads_are_checked_and_limited_to_working_drivers(): void
    {
        $driver = $this->driver();
        $this->actingAs($driver, 'sanctum');
        $this->renew('LTO_LICENSE', now()->subDay()->toDateString())->assertJsonValidationErrors('expiration_date');
        $this->renew('VEHICLE_OR', now()->addYear()->toDateString())->assertJsonValidationErrors('document_type');
        // The onboarding upload is closed to working drivers, so nothing skips the review.
        $this->post('/api/v1/driver/documents', ['document_type' => 'NBI_CLEARANCE', 'file' => UploadedFile::fake()->image('n.jpg'), 'expiration_date' => now()->addYear()->toDateString()], ['Accept' => 'application/json'])
            ->assertStatus(409);

        $this->app['auth']->forgetGuards();
        $applicant = $this->driver('SUBMITTED');
        $this->actingAs($applicant, 'sanctum')->getJson('/api/v1/driver/renewals')->assertForbidden();
    }

    public function test_reminders_go_out_30_and_7_days_before_expiry(): void
    {
        $this->driver('APPROVED', license: '+30 days');
        $this->driver('APPROVED', mtop: '+7 days');
        $this->driver('APPROVED', license: '+12 days');

        $this->artisan('itrike:remind-expiries')->expectsOutputToContain('2 reminder(s) sent.')->assertSuccessful();
        $this->assertContains('Your driver\'s license expires in 30 days', $this->pushes);
        $this->assertContains('Your MTOP franchise expires in 7 days', $this->pushes);
    }
}
