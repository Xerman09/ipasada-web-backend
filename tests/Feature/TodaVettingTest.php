<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\KycVerification;
use App\Models\Toda;
use App\Models\User;
use App\Services\PushNotificationService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Mockery;
use Tests\TestCase;

class TodaVettingTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Toda $toda;

    private Toda $otherToda;

    private User $president;

    /** @var list<string> push titles sent */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->toda = Toda::firstOrFail();
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $this->otherToda = Toda::create([
            'name' => 'Riverside TODA', 'code' => 'RIV-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326),
        ]);
        $this->president = $this->user(UserRole::TODA_PRESIDENT, $this->toda->id);

        $push = Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('send')->andReturnUsing(function (User $u, string $title) {
            $this->pushes[] = $title;

            return true;
        });
        $this->app->instance(PushNotificationService::class, $push);
    }

    private function user(UserRole $role, ?string $todaId = null): User
    {
        return User::create([
            'full_name' => $role->value.' '.++$this->n, 'phone_number' => '+6391400000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => $role, 'toda_id' => $todaId,
        ]);
    }

    /** A submitted application to $toda with the requested body number. */
    private function applicant(?Toda $toda = null, string $body = 'T-050', string $status = 'SUBMITTED'): User
    {
        $driver = $this->user(UserRole::DRIVER);
        DriverProfile::create(['user_id' => $driver->id, 'license_number' => 'L'.$this->n, 'license_expiration_date' => now()->addYear(), 'verification_status' => $status]);
        DriverTodaMembership::create(['driver_id' => $driver->id, 'toda_id' => ($toda ?? $this->toda)->id, 'body_number' => $body, 'is_active' => false]);
        DriverDocument::create(['driver_id' => $driver->id, 'document_type' => 'LTO_LICENSE', 'file_path' => "drivers/{$driver->id}/secret.jpg", 'expiration_date' => now()->addYear()]);
        KycVerification::create(['user_id' => $driver->id, 'status' => 'VERIFIED', 'liveness_score' => 97.5]);

        return $driver;
    }

    private function asPresident(): static
    {
        return $this->actingAs($this->president, 'sanctum');
    }

    public function test_pending_lists_only_submitted_applications_to_the_presidents_toda(): void
    {
        $mine = $this->applicant();
        $this->applicant($this->otherToda);
        $this->applicant(status: 'DRAFT');

        $res = $this->asPresident()->getJson('/api/v1/toda/drivers/pending')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.driver_id', $mine->id)->assertJsonPath('0.requested_body_number', 'T-050')
            ->assertJsonPath('0.kyc.liveness_score', 97.5)->assertJsonPath('0.documents.0.document_type', 'LTO_LICENSE');

        $this->assertStringNotContainsString('secret.jpg', $res->getContent(), 'vault keys are never listed');
    }

    public function test_endorse_activates_membership_and_moves_to_admin_review(): void
    {
        $driver = $this->applicant();

        $this->asPresident()->postJson("/api/v1/toda/drivers/{$driver->id}/endorse", ['body_number' => 't-051'])
            ->assertOk()->assertJsonPath('body_number', 'T-051')->assertJsonPath('verification_status', 'ENDORSED_BY_TODA');

        $membership = DriverTodaMembership::where('driver_id', $driver->id)->first();
        $this->assertTrue($membership->is_active);
        $this->assertNotNull($membership->endorsed_at);
        $this->assertSame('ENDORSED_BY_TODA', $driver->driverProfile->fresh()->verification_status);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'driver_endorsed_by_toda', 'user_id' => $this->president->id]);
        $this->assertSame(['Your TODA endorsed you'], $this->pushes);

        // Already endorsed: nothing left to vet.
        $this->postJson("/api/v1/toda/drivers/{$driver->id}/endorse")->assertNotFound();
    }

    public function test_endorse_defaults_to_the_requested_number_and_it_must_be_free_in_this_toda(): void
    {
        $member = $this->applicant(body: 'T-007');
        $this->asPresident()->postJson("/api/v1/toda/drivers/{$member->id}/endorse")->assertOk()->assertJsonPath('body_number', 'T-007');

        $clash = $this->applicant(body: 'T-007');
        $this->postJson("/api/v1/toda/drivers/{$clash->id}/endorse")->assertStatus(422)
            ->assertJsonPath('errors.body_number.0', 'Body number T-007 is already assigned to another active driver in your TODA.');

        // The same number is fine in a different TODA.
        $elsewhere = $this->applicant($this->otherToda, 'T-007');
        $otherPresident = $this->user(UserRole::TODA_PRESIDENT, $this->otherToda->id);
        $this->actingAs($otherPresident, 'sanctum')->postJson("/api/v1/toda/drivers/{$elsewhere->id}/endorse")->assertOk();
    }

    public function test_driver_active_in_another_toda_cannot_be_endorsed(): void
    {
        $driver = $this->applicant();
        DriverTodaMembership::create(['driver_id' => $driver->id, 'toda_id' => $this->otherToda->id, 'body_number' => 'R-1', 'is_active' => true, 'endorsed_at' => now()]);

        $this->asPresident()->postJson("/api/v1/toda/drivers/{$driver->id}/endorse")->assertStatus(422)
            ->assertJsonPath('errors.body_number.0', 'This driver is still an active member of another TODA. They must leave it first.');
    }

    public function test_reject_needs_notes_and_the_driver_sees_them(): void
    {
        $driver = $this->applicant();

        $this->asPresident()->postJson("/api/v1/toda/drivers/{$driver->id}/reject")->assertStatus(422)->assertJsonValidationErrors('notes');
        $this->postJson("/api/v1/toda/drivers/{$driver->id}/reject", ['notes' => 'Blurry'])->assertStatus(422)->assertJsonValidationErrors('notes');

        $notes = 'Your NBI clearance photo is blurry. Please upload a clearer copy.';
        $this->postJson("/api/v1/toda/drivers/{$driver->id}/reject", ['notes' => $notes])->assertOk()->assertJsonPath('verification_status', 'REJECTED');

        $profile = $driver->driverProfile->fresh();
        $this->assertSame('REJECTED', $profile->verification_status);
        $this->assertSame($notes, $profile->rejection_reason);
        $this->assertNotNull($profile->rejected_at);
        $this->assertSame(0, DriverTodaMembership::where('driver_id', $driver->id)->count(), 'the application is withdrawn from the TODA');
        $this->assertSame(['Your application needs changes'], $this->pushes);

        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/onboarding')->assertOk()
            ->assertJsonPath('verification_status', 'REJECTED')->assertJsonPath('rejection_reason', $notes);
    }

    public function test_presidents_cannot_vet_other_todas_and_other_roles_are_blocked(): void
    {
        $outsider = $this->applicant($this->otherToda);
        $this->asPresident()->postJson("/api/v1/toda/drivers/{$outsider->id}/endorse")->assertNotFound();
        $this->postJson("/api/v1/toda/drivers/{$outsider->id}/reject", ['notes' => 'Not our member at all.'])->assertNotFound();
        $this->assertSame('SUBMITTED', $outsider->driverProfile->fresh()->verification_status);

        $this->actingAs($this->user(UserRole::ADMIN), 'sanctum')->getJson('/api/v1/toda/drivers/pending')->assertForbidden();
        $this->actingAs($outsider, 'sanctum')->getJson('/api/v1/toda/drivers/pending')->assertForbidden();
        $this->actingAs($this->user(UserRole::TODA_PRESIDENT), 'sanctum')->getJson('/api/v1/toda/drivers/pending')
            ->assertForbidden()->assertJsonPath('message', 'Your account is not assigned to a TODA yet. Ask an administrator to attach you.');
    }

    public function test_the_database_rejects_duplicate_active_body_numbers_with_422(): void
    {
        $first = $this->applicant(body: 'T-099');
        $this->asPresident()->postJson("/api/v1/toda/drivers/{$first->id}/endorse")->assertOk();
        $second = $this->applicant(body: 'T-099');

        // The unique index itself refuses a second active T-099 in this TODA...
        try {
            DriverTodaMembership::where('driver_id', $second->id)->update(['is_active' => true, 'endorsed_at' => now()]);
            $this->fail('Expected the unique_active_body_per_toda index to refuse the duplicate.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        // ...and when that happens during an API request (validation skipped, as in a race) the client gets 422.
        Route::middleware('api')->post('/api/test/race-endorse/{driver}', function (string $driver) {
            DriverTodaMembership::where('driver_id', $driver)->update(['is_active' => true, 'endorsed_at' => now()]);
        });
        $this->postJson("/api/test/race-endorse/{$second->id}")->assertStatus(422)
            ->assertJsonPath('errors.body_number.0', 'This body number is already assigned to another active driver in this TODA.');

        // Inactive (pending) and other-TODA copies of the number are allowed.
        $this->assertSame(2, DriverTodaMembership::where('body_number', 'T-099')->count());
    }

    public function test_a_draft_application_cannot_be_vetted(): void
    {
        $draft = $this->applicant(status: 'DRAFT');
        $this->asPresident()->postJson("/api/v1/toda/drivers/{$draft->id}/endorse")->assertStatus(409);
    }

    public function test_web_portal_uses_the_same_rules(): void
    {
        $driver = $this->applicant();
        $membership = DriverTodaMembership::where('driver_id', $driver->id)->first();

        $this->actingAs($this->president)->post("/toda/vetting/{$membership->id}/reject", ['reason' => 'Upload your vehicle CR, it is missing.'])
            ->assertRedirect()->assertSessionHas('status');
        $this->assertSame('Upload your vehicle CR, it is missing.', $driver->driverProfile->fresh()->rejection_reason);
    }
}
