<?php

namespace Tests\Feature;

use App\Contracts\KycProvider;
use App\Enums\UserRole;
use App\Exceptions\KycProviderException;
use App\Models\DriverProfile;
use App\Models\IdentityBlacklist;
use App\Models\KycVerification;
use App\Models\PassengerProfile;
use App\Models\User;
use App\Services\Kyc\HttpKycProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KycTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    /** What the stub vendor returns next; null makes it fail. */
    private ?array $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vendor = $this->vendorResult();

        $test = $this;
        $this->app->instance(KycProvider::class, new class($test) implements KycProvider
        {
            public function __construct(private readonly KycTest $test) {}

            public function verify(UploadedFile $selfie, UploadedFile $idImage, string $idType, ?string $expectedIdNumber = null): array
            {
                return $this->test->vendorResponse() ?? throw new KycProviderException('vendor down');
            }

            public function compareFaces(string $selfie, string $reference): float
            {
                return 99.0;
            }
        });
    }

    public function vendorResponse(): ?array
    {
        return $this->vendor;
    }

    private function vendorResult(float $liveness = 98.2, array $ocr = []): array
    {
        return [
            'liveness_score' => $liveness,
            'face_match_score' => 97.0,
            'ocr' => [
                'id_number' => 'N01-23-456789', 'license_type' => 'PROFESSIONAL', 'restriction_codes' => ['A', 'A1'],
                'expiration_date' => now()->addYears(2)->toDateString(), ...$ocr,
            ],
        ];
    }

    private function passenger(): User
    {
        $user = User::create([
            'full_name' => 'Pia Passenger', 'phone_number' => '+6391800000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => UserRole::PASSENGER,
        ]);
        PassengerProfile::create(['user_id' => $user->id]);

        return $user;
    }

    private function driver(string $license = 'N01-23-456789'): User
    {
        $user = User::create([
            'full_name' => 'Dan Driver', 'phone_number' => '+6391800000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => UserRole::DRIVER,
        ]);
        DriverProfile::create(['user_id' => $user->id, 'license_number' => $license]);

        return $user;
    }

    private function submit(User $user, string $idType = 'LTO_DRIVERS_LICENSE')
    {
        return $this->actingAs($user, 'sanctum')->post('/api/v1/kyc/verify', [
            'selfie' => UploadedFile::fake()->image('selfie.jpg', 480, 640),
            'id_image' => UploadedFile::fake()->image('id.jpg', 860, 540),
            'id_type' => $idType,
        ], ['Accept' => 'application/json']);
    }

    public function test_passenger_who_passes_moves_to_tier_2_and_no_id_number_is_stored(): void
    {
        $user = $this->passenger();
        $this->vendor = $this->vendorResult(ocr: ['license_type' => null, 'restriction_codes' => []]);

        $this->submit($user, 'PHILSYS_NATIONAL_ID')->assertCreated()
            ->assertJsonPath('status', 'VERIFIED')->assertJsonPath('kyc_tier', 'TIER_2_VERIFIED')->assertJsonPath('reasons', []);

        $record = KycVerification::firstOrFail();
        $this->assertEquals(98.2, $record->liveness_score);
        $this->assertSame(IdentityBlacklist::hashIdentifier('N0123456789'), $record->id_number_hash);
        $this->assertSame('6789', $record->ocr_data['id_number_last4']);
        $this->assertStringNotContainsString('456789', json_encode($record->ocr_data));

        $this->submit($user, 'PHILSYS_NATIONAL_ID')->assertStatus(409);
        $this->getJson('/api/v1/kyc/status')->assertOk()->assertJsonPath('status', 'VERIFIED');
    }

    public function test_liveness_below_95_percent_is_rejected(): void
    {
        $user = $this->passenger();
        $this->vendor = $this->vendorResult(94.99);

        $this->submit($user, 'PASSPORT')->assertStatus(422)->assertJsonPath('status', 'REJECTED')->assertJsonPath('kyc_tier', 'TIER_1_BASIC');
        $this->assertStringContainsString('at least 95', KycVerification::firstOrFail()->rejection_reason);

        // Exactly 95% passes.
        $this->vendor = $this->vendorResult(95.0);
        $this->submit($user, 'PASSPORT')->assertCreated();
    }

    public function test_driver_needs_a_professional_license_with_restriction_a1(): void
    {
        $this->vendor = $this->vendorResult(ocr: ['license_type' => 'NON-PROFESSIONAL', 'restriction_codes' => ['B', 'B1']]);
        $res = $this->submit($this->driver())->assertStatus(422);
        $this->assertCount(2, $res->json('reasons'));

        // Legacy cards print restriction "1", sometimes as one comma-separated string.
        $this->vendor = $this->vendorResult(ocr: ['restriction_codes' => '1, 2']);
        $this->submit($this->driver('N02-11-000001'))->assertStatus(422)->assertJsonFragment(['The license in the photo is not the one you signed up with.']);

        $this->submit($this->driver('n01 23 456789'))->assertCreated()->assertJsonPath('kyc_tier', null);
    }

    public function test_driver_must_use_an_lto_license_and_others_cannot_use_kyc(): void
    {
        $this->submit($this->driver(), 'PASSPORT')->assertStatus(422)->assertJsonValidationErrors('id_type');

        $admin = User::create(['full_name' => 'Ada Admin', 'phone_number' => '+639180000099', 'password' => 'unused-password', 'role' => UserRole::ADMIN]);
        $this->submit($admin)->assertForbidden();
        $this->assertDatabaseCount('kyc_verifications', 0);
    }

    public function test_blacklisted_or_already_used_ids_are_rejected(): void
    {
        $admin = User::create(['full_name' => 'Ada Admin', 'phone_number' => '+639180000099', 'password' => 'unused-password', 'role' => UserRole::ADMIN]);

        $this->submit($this->passenger(), 'UMID')->assertCreated();
        $this->submit($this->passenger(), 'UMID')->assertStatus(422)
            ->assertJsonFragment(['This ID was already used to verify another iTrike account.']);

        IdentityBlacklist::create(['national_id_hash' => IdentityBlacklist::hashIdentifier('N01-23-456789'), 'reason' => 'Fraud', 'blacklisted_by' => $admin->id]);
        $this->submit($this->passenger(), 'UMID')->assertStatus(422)->assertJsonFragment(['This ID cannot be used on iTrike. Contact iTrike support.']);
    }

    public function test_vendor_failure_returns_503_and_records_nothing(): void
    {
        $this->vendor = null;
        $this->submit($this->passenger(), 'PASSPORT')->assertStatus(503);
        $this->assertDatabaseCount('kyc_verifications', 0);
    }

    public function test_uploads_are_validated(): void
    {
        $this->actingAs($this->passenger(), 'sanctum')->postJson('/api/v1/kyc/verify', ['id_type' => 'PASSPORT'])
            ->assertStatus(422)->assertJsonValidationErrors(['selfie', 'id_image']);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/kyc/verify')->assertUnauthorized();
    }

    public function test_http_provider_maps_the_vendor_response_and_raises_on_errors(): void
    {
        Http::fake(['kyc.example/*' => Http::sequence()
            ->push(['liveness_score' => '97.5', 'face_match_score' => 93, 'ocr' => ['id_number' => 'X1']])
            ->push(['error' => 'bad key'], 401)]);
        $provider = new HttpKycProvider('https://kyc.example/v1/verify', 'secret');
        $selfie = UploadedFile::fake()->image('s.jpg');
        $id = UploadedFile::fake()->image('i.jpg');

        $this->assertSame(['liveness_score' => 97.5, 'face_match_score' => 93.0, 'ocr' => ['id_number' => 'X1']], $provider->verify($selfie, $id, 'PASSPORT'));
        Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer secret') && $req->isMultipart());

        $this->expectException(KycProviderException::class);
        $provider->verify($selfie, $id, 'PASSPORT');
    }
}
