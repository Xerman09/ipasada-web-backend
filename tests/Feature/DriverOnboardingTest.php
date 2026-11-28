<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Controllers\Api\V1\DriverOnboardingController;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\IdentityBlacklist;
use App\Models\KycVerification;
use App\Models\Toda;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

class DriverOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Toda $toda;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private_vault');
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->toda = Toda::firstOrFail();
    }

    private function driver(string $status = 'DRAFT'): User
    {
        $user = User::create([
            'full_name' => 'New Driver', 'phone_number' => '+6391600000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => UserRole::DRIVER,
        ]);
        DriverProfile::create(['user_id' => $user->id, 'license_number' => 'D'.$this->n, 'verification_status' => $status]);

        return $user;
    }

    private function profilePayload(array $overrides = []): array
    {
        return [
            'first_name' => 'Juan', 'middle_name' => 'Reyes', 'last_name' => 'Santos', 'email' => 'juan@example.com', 'license_number' => 'n03-12-345678',
            'license_expiration_date' => now()->addYears(2)->toDateString(), 'toda_id' => $this->toda->id,
            'requested_body_number' => 't-021', ...$overrides,
        ];
    }

    private function vehiclePayload(array $overrides = []): array
    {
        return [
            'plate_number' => '123-abc', 'mtop_number' => 'MTOP-2026-0101', 'mtop_expiration_date' => now()->addYear()->toDateString(),
            'make_model' => 'Honda TMX 155', 'chassis_number' => 'chs123', 'engine_number' => 'eng456', ...$overrides,
        ];
    }

    private function upload(string $type, ?string $expires = '+1 year', ?UploadedFile $file = null)
    {
        return $this->post('/api/v1/driver/documents', array_filter([
            'document_type' => $type,
            'file' => $file ?? UploadedFile::fake()->image("{$type}.jpg"),
            'expiration_date' => $expires ? now()->modify($expires)->toDateString() : null,
        ]), ['Accept' => 'application/json']);
    }

    public function test_full_onboarding_flow_ends_in_submitted(): void
    {
        $driver = $this->driver();
        $this->actingAs($driver, 'sanctum');

        $this->postJson('/api/v1/driver/submit')->assertStatus(422)->assertJsonPath('gates.profile', false);

        $this->postJson('/api/v1/driver/profile', $this->profilePayload())->assertOk()->assertJsonPath('gates.profile', true)
            ->assertJsonPath('toda.requested_body_number', 'T-021');
        $this->assertSame('N03-12-345678', $driver->driverProfile->fresh()->license_number);
        $this->assertSame(['Juan', 'Reyes', 'Santos', 'Juan Reyes Santos'], [$driver->fresh()->first_name, $driver->fresh()->middle_name, $driver->fresh()->last_name, $driver->fresh()->full_name]);
        $this->assertDatabaseHas('driver_toda_memberships', ['driver_id' => $driver->id, 'toda_id' => $this->toda->id, 'is_active' => false, 'endorsed_at' => null]);

        foreach (['LTO_LICENSE', 'NBI_CLEARANCE', 'MTOP_FRANCHISE'] as $type) {
            $this->upload($type)->assertCreated();
        }
        $this->upload('VEHICLE_OR', null)->assertCreated();
        $this->upload('VEHICLE_CR', null, UploadedFile::fake()->create('cr.pdf', 200, 'application/pdf'))->assertCreated();

        $this->postJson('/api/v1/driver/vehicle', $this->vehiclePayload())->assertCreated()->assertJsonPath('vehicle.plate_number', '123-ABC');

        // eKYC (Task 2.4) is the remaining gate.
        $this->postJson('/api/v1/driver/submit')->assertStatus(422)->assertJsonPath('missing', ['selfie and ID check']);
        KycVerification::create(['user_id' => $driver->id, 'status' => 'VERIFIED', 'liveness_score' => 98]);

        $this->postJson('/api/v1/driver/submit')->assertOk()->assertJsonPath('verification_status', 'SUBMITTED');

        // Under review: nothing can change.
        $this->postJson('/api/v1/driver/profile', $this->profilePayload())->assertForbidden();
        $this->postJson('/api/v1/driver/vehicle', $this->vehiclePayload())->assertForbidden();
        $this->upload('NBI_CLEARANCE')->assertForbidden();
    }

    public function test_documents_go_to_the_private_vault_under_hashed_names(): void
    {
        $driver = $this->driver();
        $res = $this->actingAs($driver, 'sanctum')
            ->upload('LTO_LICENSE', '+1 year', UploadedFile::fake()->image('my-license-juan.jpg'))->assertCreated();

        $doc = DriverDocument::firstOrFail();
        $this->assertMatchesRegularExpression("#^drivers/{$driver->id}/[a-f0-9]{64}\\.jpg$#", $doc->file_path);
        Storage::disk('private_vault')->assertExists($doc->file_path);
        $this->assertStringNotContainsString('my-license', $doc->file_path);

        // The response never exposes the key or a URL.
        $this->assertStringNotContainsString('drivers/', $res->getContent());
        $this->assertArrayNotHasKey('file_path', $res->json('document'));
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'driver_document_uploaded', 'user_id' => $driver->id]);
    }

    public function test_reupload_replaces_the_old_copy_and_input_is_validated(): void
    {
        $this->actingAs($this->driver(), 'sanctum');

        $this->upload('NBI_CLEARANCE', null)->assertStatus(422)->assertJsonValidationErrors('expiration_date');
        $this->upload('NBI_CLEARANCE', '-1 day')->assertStatus(422)->assertJsonValidationErrors('expiration_date');
        $this->upload('PRE_SHIFT_SELFIE')->assertStatus(422)->assertJsonValidationErrors('document_type');
        $this->upload('VEHICLE_OR', null, UploadedFile::fake()->create('x.exe', 10, 'application/octet-stream'))
            ->assertStatus(422)->assertJsonValidationErrors('file');

        $this->upload('NBI_CLEARANCE')->assertCreated();
        $this->upload('NBI_CLEARANCE', '+2 years')->assertCreated();
        $this->assertSame(1, DriverDocument::where('document_type', 'NBI_CLEARANCE')->count());
        $this->assertSame(2, DriverDocument::withoutGlobalScopes()->where('document_type', 'NBI_CLEARANCE')->count());
    }

    public function test_profile_rejects_blacklisted_duplicate_and_expired_licenses(): void
    {
        $other = $this->driver('APPROVED');
        $other->driverProfile->update(['license_number' => 'N03-12-345678']);
        $this->actingAs($this->driver(), 'sanctum');

        $this->postJson('/api/v1/driver/profile', $this->profilePayload())->assertStatus(422)->assertJsonValidationErrors('license_number');
        $this->postJson('/api/v1/driver/profile', $this->profilePayload(['license_number' => 'Z9', 'license_expiration_date' => now()->subDay()->toDateString()]))
            ->assertStatus(422)->assertJsonValidationErrors('license_expiration_date');
        $this->postJson('/api/v1/driver/profile', $this->profilePayload(['license_number' => 'Z9', 'toda_id' => '00000000-0000-0000-0000-000000000000']))
            ->assertStatus(422)->assertJsonValidationErrors('toda_id');

        IdentityBlacklist::create(['license_number_hash' => IdentityBlacklist::hashIdentifier('Z9'), 'reason' => 'Fraud', 'blacklisted_by' => $other->id]);
        $this->postJson('/api/v1/driver/profile', $this->profilePayload(['license_number' => 'Z9']))->assertForbidden();
    }

    public function test_switching_toda_moves_the_pending_application(): void
    {
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $other = Toda::create([
            'name' => 'Other TODA', 'code' => 'OTHER-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326),
        ]);
        $driver = $this->driver();
        $this->actingAs($driver, 'sanctum');

        $this->postJson('/api/v1/driver/profile', $this->profilePayload())->assertOk();
        $this->postJson('/api/v1/driver/profile', $this->profilePayload(['toda_id' => $other->id]))->assertOk()->assertJsonPath('toda.toda_id', $other->id);
        $this->assertSame(1, DriverTodaMembership::where('driver_id', $driver->id)->count());
    }

    public function test_vehicle_identifiers_must_be_unique_and_mtop_current(): void
    {
        $owner = $this->driver('APPROVED');
        Vehicle::create(['driver_id' => $owner->id, 'plate_number' => '123-ABC', 'mtop_number' => 'M1', 'mtop_expiration_date' => now()->addYear(),
            'chassis_number' => 'CHS123', 'engine_number' => 'ENG999']);
        $driver = $this->driver();
        $this->actingAs($driver, 'sanctum');

        $this->postJson('/api/v1/driver/vehicle', $this->vehiclePayload())->assertStatus(422)->assertJsonValidationErrors(['plate_number', 'chassis_number']);
        $this->postJson('/api/v1/driver/vehicle', $this->vehiclePayload(['plate_number' => '456-DEF', 'chassis_number' => 'NEW1', 'mtop_expiration_date' => now()->subDay()->toDateString()]))
            ->assertStatus(422)->assertJsonValidationErrors('mtop_expiration_date');

        // Saving again updates the same tricycle.
        $this->postJson('/api/v1/driver/vehicle', $this->vehiclePayload(['plate_number' => '456-DEF', 'chassis_number' => 'NEW1']))->assertCreated();
        $this->postJson('/api/v1/driver/vehicle', $this->vehiclePayload(['plate_number' => '456-DEF', 'chassis_number' => 'NEW1', 'make_model' => 'Yamaha']))->assertOk();
        $this->assertSame(1, $driver->vehicles()->count());
    }

    public function test_only_drivers_can_use_onboarding_and_approved_drivers_cannot_edit(): void
    {
        $passenger = User::create(['full_name' => 'P', 'phone_number' => '+639160000099', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        $this->actingAs($passenger, 'sanctum')->getJson('/api/v1/driver/onboarding')->assertForbidden();

        $this->actingAs($this->driver('APPROVED'), 'sanctum')->postJson('/api/v1/driver/profile', $this->profilePayload())
            ->assertForbidden()->assertJsonPath('message', 'Your application is already approved. Contact your TODA president to change these details.');
        $this->getJson('/api/v1/driver/todas')->assertOk()->assertJsonFragment(['code' => $this->toda->code]);
    }

    public function test_rejected_application_can_be_fixed_and_resubmitted(): void
    {
        $driver = $this->driver('REJECTED');
        $this->actingAs($driver, 'sanctum');
        $this->postJson('/api/v1/driver/profile', $this->profilePayload())->assertOk();
        $this->postJson('/api/v1/driver/vehicle', $this->vehiclePayload())->assertCreated();
        foreach (DriverOnboardingController::REQUIRED_DOCUMENTS as $type) {
            $this->upload($type)->assertCreated();
        }
        KycVerification::create(['user_id' => $driver->id, 'status' => 'VERIFIED', 'liveness_score' => 97]);

        $this->postJson('/api/v1/driver/submit')->assertOk()->assertJsonPath('verification_status', 'SUBMITTED');
    }
}
