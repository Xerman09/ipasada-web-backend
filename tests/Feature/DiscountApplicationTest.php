<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DiscountApplication;
use App\Models\PassengerProfile;
use App\Models\SystemActivityLog;
use App\Models\Terminal;
use App\Models\User;
use App\Services\FareCalculatorService;
use App\Services\PushNotificationService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Mockery;
use Tests\TestCase;

/** Senior, PWD and student fare discounts: sent from the app, checked in the portal. */
class DiscountApplicationTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private_vault');
        $push = Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('send')->andReturn(true);
        $this->app->instance(PushNotificationService::class, $push);
    }

    private function passenger(string $birthDate = '1990-05-01'): User
    {
        $user = User::create(['full_name' => 'Lola Remedios', 'phone_number' => '+6391900000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT),
            'password' => 'unused-password', 'role' => UserRole::PASSENGER, 'birth_date' => $birthDate]);
        PassengerProfile::create(['user_id' => $user->id]);

        return $user;
    }

    private function send(array $overrides = [])
    {
        return $this->post('/api/v1/me/discount', [
            'discount_type' => 'PWD', 'id_number' => 'RR-0412-2023-0098', 'id_image' => UploadedFile::fake()->image('id.jpg'), ...$overrides,
        ], ['Accept' => 'application/json']);
    }

    public function test_a_passenger_sends_an_id_and_only_the_last_four_are_kept(): void
    {
        $user = $this->passenger();
        $this->actingAs($user, 'sanctum');

        $this->send()->assertCreated()
            ->assertJsonPath('active', null)
            ->assertJsonPath('latest_application.status', 'PENDING')
            ->assertJsonPath('latest_application.id_number_last4', '0098');
        $this->assertDatabaseMissing('discount_applications', ['id_number_last4' => 'RR-0412-2023-0098']);
        Storage::disk('private_vault')->assertExists(DiscountApplication::first()->file_path);

        // Sending again replaces the waiting one.
        $this->send(['discount_type' => 'STUDENT', 'id_expires_on' => now()->addMonths(6)->format('Y-m-d')])->assertCreated();
        $this->assertSame(1, DiscountApplication::where('user_id', $user->id)->count());
        $this->getJson('/api/v1/me/discount')->assertJsonPath('latest_application.discount_type', 'STUDENT');
    }

    public function test_requests_are_checked(): void
    {
        $this->actingAs($this->passenger(), 'sanctum');

        $this->send(['discount_type' => 'SENIOR'])->assertJsonValidationErrors('discount_type');
        $this->send(['discount_type' => 'STUDENT'])->assertJsonValidationErrors('id_expires_on');
        $this->send(['discount_type' => 'STUDENT', 'id_expires_on' => now()->subDay()->format('Y-m-d')])->assertJsonValidationErrors('id_expires_on');
        $this->send(['id_number' => '--'])->assertJsonValidationErrors('id_number');
        $this->send(['id_image' => UploadedFile::fake()->create('id.pdf', 100, 'application/pdf')])->assertJsonValidationErrors('id_image');

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->passenger('1950-01-01'), 'sanctum');
        $this->send(['discount_type' => 'SENIOR'])->assertCreated();
    }

    public function test_approval_turns_the_discount_on_and_rejection_explains_why(): void
    {
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $lola = $this->passenger('1950-01-01');
        $this->actingAs($lola, 'sanctum');
        $this->send(['discount_type' => 'SENIOR'])->assertCreated();
        $application = DiscountApplication::firstOrFail();

        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->actingAs($admin)->get('/admin/discounts')->assertOk()->assertSee('Lola Remedios');
        $this->get("/admin/discounts/{$application->id}")->assertOk()->assertSee('0098');
        $this->get("/admin/discounts/{$application->id}/image")->assertRedirect();
        $this->assertTrue(SystemActivityLog::where('action', 'discount_id_viewed')->exists());

        $this->post("/admin/discounts/{$application->id}/approve")->assertRedirect('/admin/discounts');
        $profile = $lola->passengerProfile->fresh();
        $this->assertSame('SENIOR', $profile->discount_type);
        $this->assertTrue($profile->discount_id_verified);

        // The fare is 20% off from now on.
        $toda = Terminal::firstOrFail();
        $fares = app(FareCalculatorService::class);
        $p = $toda->location;
        $quote = $fares->calculateFare($toda->toda_id, 'IRIDE', new Point($p->latitude, $p->longitude, 4326), new Point($p->latitude + 0.02, $p->longitude, 4326), now(), $lola->fresh());
        $this->assertSame('SENIOR', $quote->discountType);

        $this->post("/admin/discounts/{$application->id}/approve")->assertStatus(422);

        // A second passenger is rejected with a reason they can read.
        $this->app['auth']->forgetGuards();
        $ben = $this->passenger();
        $this->actingAs($ben, 'sanctum');
        $this->send()->assertCreated();
        $second = DiscountApplication::where('user_id', $ben->id)->firstOrFail();
        $this->actingAs($admin)->post("/admin/discounts/{$second->id}/reject", ['reason' => 'The photo is blurry, please retake it.'])->assertRedirect();
        $this->actingAs($ben, 'sanctum')->getJson('/api/v1/me/discount')
            ->assertJsonPath('latest_application.status', 'REJECTED')
            ->assertJsonPath('latest_application.rejection_reason', 'The photo is blurry, please retake it.');
    }

    public function test_an_expired_student_discount_stops_applying(): void
    {
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $user = $this->passenger();
        $user->passengerProfile->update(['discount_type' => 'STUDENT', 'discount_id_verified' => true, 'discount_expires_on' => now()->subDay()->format('Y-m-d')]);
        $t = Terminal::firstOrFail();
        $p = $t->location;
        $quote = app(FareCalculatorService::class)->calculateFare($t->toda_id, 'IRIDE', new Point($p->latitude, $p->longitude, 4326), new Point($p->latitude + 0.02, $p->longitude, 4326), now(), $user->fresh());

        $this->assertSame('NONE', $quote->discountType);
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/me/discount')->assertJsonPath('active', null);
    }
}
