<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Toda;
use App\Models\TodaApplication;
use App\Models\User;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TodaApplicationTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+639175550101';

    private const PASSWORD = 'TodaPass2026';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(SystemConfigurationSeeder::class);
        Storage::fake('private_vault');
    }

    private function payload(array $overrides = []): array
    {
        return [
            'toda_name' => 'Barangay Uno Riverside TODA',
            'lgu_municipality' => 'San Pablo City',
            'area_served' => 'Brgy. I to III, riverside to public market',
            'member_count' => 42,
            'accreditation_number' => 'TODA-2026-0142',
            'boundary' => json_encode([[14.07, 121.32], [14.07, 121.33], [14.08, 121.33]]),
            'president_name' => 'Ramon Dela Cruz',
            'phone_number' => self::PHONE,
            'email' => 'ramon@example.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'accreditation_file' => UploadedFile::fake()->create('accreditation.pdf', 200, 'application/pdf'),
            'president_id_file' => UploadedFile::fake()->image('id.jpg'),
            'consent' => '1',
            ...$overrides,
        ];
    }

    private function apply(array $overrides = []): TodaApplication
    {
        $this->post('/toda-application', $this->payload($overrides))->assertRedirect('/toda-application/submitted');

        return TodaApplication::latest()->firstOrFail();
    }

    private function admin(): User
    {
        return User::factory()->role(UserRole::ADMIN)->create();
    }

    public function test_the_public_form_and_status_pages_open_without_signing_in(): void
    {
        $this->get('/toda-application')->assertOk()->assertSee('Bring your TODA onto iPasada');
        $this->get('/toda-application/status')->assertOk()->assertSee('Check your TODA application');
        $this->get('/login')->assertOk()->assertSee('Register your TODA');
    }

    public function test_a_toda_can_apply_and_nothing_goes_live_before_approval(): void
    {
        $res = $this->post('/toda-application', $this->payload());
        $res->assertRedirect('/toda-application/submitted');

        $application = TodaApplication::firstOrFail();
        $this->assertSame('PENDING', $application->status);
        $this->assertMatchesRegularExpression('/^TA-[2-9A-HJ-NP-Z]{6}$/', $application->reference);
        $this->assertTrue(Hash::check(self::PASSWORD, $application->password));
        $this->assertNotNull($application->consented_at);
        Storage::disk('private_vault')->assertExists($application->accreditation_file_path);
        Storage::disk('private_vault')->assertExists($application->president_id_file_path);

        // No TODA and no portal account yet.
        $this->assertSame(0, Toda::count());
        $this->assertDatabaseMissing('users', ['phone_number' => self::PHONE]);
        $this->post('/login', ['phone_number' => self::PHONE, 'password' => self::PASSWORD]);
        $this->assertGuest();

        $this->withSession(['reference' => $application->reference])->get('/toda-application/submitted')->assertSee($application->reference);
    }

    public function test_application_needs_papers_consent_an_area_and_a_free_number(): void
    {
        $this->post('/toda-application', $this->payload(['accreditation_file' => null, 'consent' => null, 'boundary' => '[[14.07,121.32]]']))
            ->assertSessionHasErrors(['accreditation_file', 'consent']);
        $this->post('/toda-application', $this->payload(['boundary' => '[[14.07,121.32]]']))->assertSessionHasErrors('boundary');
        $this->post('/toda-application', $this->payload(['boundary' => json_encode([[40.7, -74], [40.8, -74], [40.8, -73.9]])]))->assertSessionHasErrors('boundary');

        User::factory()->role(UserRole::PASSENGER)->create(['phone_number' => self::PHONE]);
        $this->post('/toda-application', $this->payload())->assertSessionHasErrors('phone_number');
        $this->assertSame(0, TodaApplication::count());
    }

    public function test_a_second_pending_application_from_the_same_number_is_refused(): void
    {
        $this->apply();
        $this->post('/toda-application', $this->payload(['toda_name' => 'Another TODA']))->assertSessionHasErrors('phone_number');
        $this->assertSame(1, TodaApplication::count());
    }

    public function test_only_admins_can_review_applications(): void
    {
        $application = $this->apply();

        $this->get('/admin/toda-applications')->assertRedirect('/login');
        $president = User::factory()->role(UserRole::TODA_PRESIDENT)->create();
        $this->actingAs($president)->get('/admin/toda-applications')->assertForbidden();
        $this->actingAs($president)->post("/admin/toda-applications/{$application->id}/approve", [])->assertForbidden();
    }

    public function test_admin_approval_creates_the_toda_and_the_presidents_portal_account(): void
    {
        $application = $this->apply();
        $admin = $this->admin();

        $this->actingAs($admin)->get('/admin/toda-applications')->assertOk()->assertSee('Barangay Uno Riverside TODA');
        $this->actingAs($admin)->get("/admin/toda-applications/{$application->id}")->assertOk()->assertSee('Approve and create TODA');
        $this->actingAs($admin)->get("/admin/toda-applications/{$application->id}/documents/president_id")->assertRedirect();
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'toda_application_document_viewed', 'user_id' => $admin->id]);

        $this->actingAs($admin)->post("/admin/toda-applications/{$application->id}/approve", [
            'name' => 'Brgy. Uno Riverside TODA',
            'code' => 'spc-uno-01',
            'lgu_municipality' => 'San Pablo City',
            'boundary' => json_encode([[14.07, 121.32], [14.07, 121.33], [14.08, 121.33], [14.08, 121.32]]),
        ])->assertRedirect();

        $toda = Toda::where('code', 'SPC-UNO-01')->firstOrFail();
        $president = User::where('phone_number', self::PHONE)->firstOrFail();
        $this->assertSame('Brgy. Uno Riverside TODA', $toda->name);
        $this->assertSame(UserRole::TODA_PRESIDENT, $president->role);
        $this->assertSame($toda->id, $president->toda_id);
        $this->assertSame($president->id, $toda->president_user_id);
        $this->assertTrue(Hash::check(self::PASSWORD, $president->password));

        $application->refresh();
        $this->assertSame('APPROVED', $application->status);
        $this->assertSame($admin->id, $application->reviewed_by);
        $this->assertSame($toda->id, $application->toda_id);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'toda_application_approved', 'user_id' => $admin->id]);

        // Approving twice does nothing.
        $this->actingAs($admin)->post("/admin/toda-applications/{$application->id}/approve", [
            'name' => 'Again', 'code' => 'AGAIN-01', 'lgu_municipality' => 'X', 'boundary' => json_encode([[14.07, 121.32], [14.07, 121.33], [14.08, 121.33]]),
        ])->assertSessionHasErrors('application');
        $this->assertSame(1, Toda::count());

        // The president signs in with the password chosen when applying.
        auth()->logout();
        $this->post('/login', ['phone_number' => self::PHONE, 'password' => self::PASSWORD])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($president);
    }

    public function test_approval_needs_a_unique_code(): void
    {
        $application = $this->apply();
        $this->actingAs($this->admin())->post("/admin/toda-applications/{$application->id}/approve", [
            'name' => 'X', 'code' => 'not a code!', 'lgu_municipality' => 'X', 'boundary' => json_encode([[14.07, 121.32], [14.07, 121.33], [14.08, 121.33]]),
        ])->assertSessionHasErrors('code');
        $this->assertSame('PENDING', $application->refresh()->status);
    }

    public function test_rejection_needs_a_reason_and_the_toda_can_see_it(): void
    {
        $application = $this->apply();
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/toda-applications/{$application->id}/reject", ['reason' => 'short'])->assertSessionHasErrors('reason');
        $this->actingAs($admin)->post("/admin/toda-applications/{$application->id}/reject", ['reason' => 'The accreditation photo is unreadable. Please send a clearer copy.'])
            ->assertRedirect('/admin/toda-applications');

        $this->assertSame('REJECTED', $application->refresh()->status);
        $this->assertSame(0, Toda::count());
        $this->assertDatabaseMissing('users', ['phone_number' => self::PHONE]);

        auth()->logout();
        $this->post('/toda-application/status', ['reference' => strtolower($application->reference), 'phone_number' => self::PHONE])
            ->assertOk()->assertSee('accreditation photo is unreadable')->assertSee('Apply again');
        $this->post('/toda-application/status', ['reference' => $application->reference, 'phone_number' => '+639170000000'])
            ->assertOk()->assertSee('No application found')->assertDontSee('accreditation photo');

        // After a rejection the same number may apply again.
        $this->apply(['toda_name' => 'Barangay Uno Riverside TODA (resubmitted)']);
        $this->assertSame(2, TodaApplication::count());
    }
}
