<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\Toda;
use App\Models\User;
use App\Rules\UniqueActiveTodaMembership;
use App\Rules\ValidYellowPlateFormat;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OnboardingRulesTest extends TestCase
{
    use RefreshDatabase;

    private Toda $toda;

    private Toda $otherToda;

    private User $driver;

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
        $this->driver = User::create(['full_name' => 'Rey', 'phone_number' => '+639150000001', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $this->driver->id, 'license_number' => 'R1', 'verification_status' => 'DRAFT']);
    }

    public static function plates(): array
    {
        return [
            '123-ABC' => ['123-ABC', '123-ABC'],
            'lowercase, no hyphen' => ['123abc', '123-ABC'],
            '1234-AB with space' => ['1234 ab', '1234-AB'],
            'legacy AB-1234' => ['AB1234', 'AB-1234'],
            'private car plate' => ['ABC-1234', null],
            'too short' => ['12-AB', null],
            'letters only' => ['ABCDEF', null],
            'symbols' => ['123_ABC', null],
        ];
    }

    #[DataProvider('plates')]
    public function test_yellow_plate_format(string $input, ?string $normalized): void
    {
        $this->assertSame($normalized, ValidYellowPlateFormat::normalize($input));
        $this->assertSame($normalized !== null, Validator::make(['p' => $input], ['p' => new ValidYellowPlateFormat])->passes());
    }

    public function test_unique_active_toda_membership_rule(): void
    {
        $rule = fn (string $todaId) => Validator::make(['toda_id' => $todaId], ['toda_id' => new UniqueActiveTodaMembership($this->driver->id)]);

        $this->assertTrue($rule($this->otherToda->id)->passes(), 'no memberships yet');

        // A pending (inactive) application elsewhere does not block.
        DriverTodaMembership::create(['driver_id' => $this->driver->id, 'toda_id' => $this->toda->id, 'body_number' => 'X1', 'is_active' => false]);
        $this->assertTrue($rule($this->otherToda->id)->passes());

        DriverTodaMembership::where('driver_id', $this->driver->id)->update(['is_active' => true, 'endorsed_at' => now()]);
        $this->assertTrue($rule($this->toda->id)->passes(), 'staying in the same TODA is fine');
        $v = $rule($this->otherToda->id);
        $this->assertTrue($v->fails());
        $this->assertStringContainsString($this->toda->name, $v->errors()->first('toda_id'));
    }

    public function test_profile_endpoint_blocks_joining_a_second_toda(): void
    {
        DriverTodaMembership::create(['driver_id' => $this->driver->id, 'toda_id' => $this->toda->id, 'body_number' => 'X1', 'is_active' => true, 'endorsed_at' => now()]);
        $this->driver->driverProfile->update(['verification_status' => 'REJECTED']);

        $this->actingAs($this->driver, 'sanctum')->postJson('/api/v1/driver/profile', [
            'full_name' => 'Rey', 'license_number' => 'R1', 'license_expiration_date' => now()->addYear()->toDateString(),
            'toda_id' => $this->otherToda->id, 'requested_body_number' => 'R-7',
        ])->assertStatus(422)->assertJsonValidationErrors('toda_id');
    }

    public function test_vehicle_endpoint_checks_plate_format_and_30_day_mtop(): void
    {
        $payload = fn (array $o = []) => [
            'plate_number' => '123 abc', 'mtop_number' => 'M-1', 'mtop_expiration_date' => now()->addDays(31)->toDateString(),
            'chassis_number' => 'C1', 'engine_number' => 'E1', ...$o,
        ];
        $this->actingAs($this->driver, 'sanctum');

        $this->postJson('/api/v1/driver/vehicle', $payload(['plate_number' => 'ABC-1234']))->assertStatus(422)->assertJsonValidationErrors('plate_number');
        $this->postJson('/api/v1/driver/vehicle', $payload(['mtop_expiration_date' => now()->addDays(30)->toDateString()]))
            ->assertStatus(422)->assertJsonValidationErrors('mtop_expiration_date')
            ->assertJsonPath('errors.mtop_expiration_date.0', 'Your MTOP franchise must be valid for more than 30 days. Renew it first.');

        $this->postJson('/api/v1/driver/vehicle', $payload())->assertCreated()->assertJsonPath('vehicle.plate_number', '123-ABC');

        // Another driver cannot register the same plate written differently.
        $other = User::create(['full_name' => 'Ben', 'phone_number' => '+639150000002', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $other->id, 'license_number' => 'R2']);
        $this->actingAs($other, 'sanctum')->postJson('/api/v1/driver/vehicle', $payload(['plate_number' => '123abc', 'chassis_number' => 'C2', 'engine_number' => 'E2']))
            ->assertStatus(422)->assertJsonValidationErrors('plate_number');
    }
}
