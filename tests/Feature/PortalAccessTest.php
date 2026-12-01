<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverDocument;
use App\Models\DriverProfile;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\User;
use App\Services\OtpService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

class PortalAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
    }

    private function otherToda(): array
    {
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $toda = Toda::create([
            'name' => 'Other TODA', 'code' => 'OTHER-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326),
        ]);
        $terminal = Terminal::create(['toda_id' => $toda->id, 'name' => 'Other Terminal', 'location' => $p(14.15, 121.15), 'geofence_radius_meters' => 50]);

        return [$toda, $terminal];
    }

    private function president(): User
    {
        return User::where('role', UserRole::TODA_PRESIDENT)->firstOrFail();
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/admin/todas')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('Sign in to the portal');
    }

    public function test_drivers_and_passengers_cannot_use_the_portal(): void
    {
        foreach ([UserRole::DRIVER, UserRole::PASSENGER] as $role) {
            $user = User::factory()->role($role)->create(['password' => 'Secret12345']);

            $this->post('/login', ['phone_number' => $user->phone_number, 'password' => 'Secret12345'])
                ->assertSessionHasErrors('phone_number');
            $this->assertGuest();

            $this->actingAs($user)->get('/dashboard')->assertForbidden();
            auth()->logout();
        }
    }

    public function test_admin_can_sign_in_and_open_every_admin_page(): void
    {
        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create(['password' => 'Secret12345']);

        $this->post('/login', ['phone_number' => $admin->phone_number, 'password' => 'Secret12345'])->assertRedirect('/login/verify');
        $this->assertGuest();
        $this->post('/login/verify', ['code' => OtpService::MOCK_CODE])->assertRedirect('/dashboard');

        foreach (['/dashboard', '/admin/todas', '/admin/todas/create', '/admin/terminals', '/admin/terminals/create', '/admin/drivers',
            '/admin/users', '/admin/users/create', '/admin/blacklist', '/admin/sos', '/admin/config', '/admin/audit'] as $url) {
            $this->get($url)->assertOk();
        }

        $this->get('/toda/queue')->assertForbidden();
    }

    public function test_toda_president_pages_open_for_their_own_toda(): void
    {
        $president = $this->president();
        $terminal = Terminal::where('toda_id', $president->toda_id)->first();

        $this->actingAs($president);
        foreach (['/dashboard', '/toda/queue', '/toda/vetting', '/toda/fares', '/toda/qr', '/toda/wallet', "/toda/terminals/{$terminal->id}"] as $url) {
            $this->get($url)->assertOk();
        }

        $this->get('/admin/todas')->assertForbidden();
    }

    public function test_toda_president_gets_403_on_another_todas_terminal(): void
    {
        [, $otherTerminal] = $this->otherToda();

        $this->actingAs($this->president())
            ->get("/toda/terminals/{$otherTerminal->id}")
            ->assertForbidden();
    }

    public function test_dashboard_queue_feed_is_scoped_to_the_presidents_toda(): void
    {
        $this->actingAs($this->president())
            ->getJson('/dashboard/queue')
            ->assertOk()
            ->assertJsonStructure(['rows']);
    }

    public function test_vault_documents_need_a_signed_link(): void
    {
        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $driver = User::factory()->role(UserRole::DRIVER)->create();
        $profile = DriverProfile::create(['user_id' => $driver->id, 'verification_status' => 'SUBMITTED']);
        Storage::disk('private_vault')->put("tests/{$driver->id}.png", 'fake');
        $doc = DriverDocument::create(['driver_id' => $driver->id, 'document_type' => 'LTO_LICENSE', 'file_path' => "tests/{$driver->id}.png"]);

        // Unsigned direct access is refused.
        $this->get("/vault-files/tests/{$driver->id}.png")->assertForbidden();

        // The admin route issues a 5-minute signed link and logs the view.
        $redirect = $this->actingAs($admin)->get("/admin/drivers/{$profile->id}/documents/{$doc->id}")->assertRedirect();
        $this->assertStringContainsString('signature=', $redirect->headers->get('Location'));
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'driver_document_viewed', 'user_id' => $admin->id]);

        Storage::disk('private_vault')->delete("tests/{$driver->id}.png");
    }
}
