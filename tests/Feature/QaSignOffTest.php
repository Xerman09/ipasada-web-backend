<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Toda;
use App\Models\User;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/**
 * Final QA sign-off: the two checklist items not already tested word for word elsewhere.
 * The other ten are mapped to their tests in docs/QA_SIGNOFF.md.
 */
class QaSignOffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
    }

    /** QA 1: $user->delete() keeps the row, flags it, and hides it from normal queries. */
    public function test_qa1_deleting_a_user_is_a_soft_delete(): void
    {
        $user = User::factory()->role(UserRole::PASSENGER)->create();

        $user->delete();

        $row = DB::table('users')->where('id', $user->id)->first();
        $this->assertNotNull($row, 'the row is kept');
        $this->assertSame(1, (int) $row->is_delete);
        $this->assertNotNull($row->deleted_at);
        $this->assertNull(User::find($user->id));
        $this->assertFalse(User::where('phone_number', $user->phone_number)->exists());
    }

    /** QA 11: a TODA president's driver and terminal views show only their own TODA. */
    public function test_qa11_toda_president_sees_no_other_toda_drivers_or_terminals(): void
    {
        $president = User::where('role', UserRole::TODA_PRESIDENT)->firstOrFail();
        $ownToda = Toda::findOrFail($president->toda_id);

        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $other = Toda::create([
            'name' => 'Leak Check TODA', 'code' => 'LEAK-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326),
        ]);
        $otherTerminal = Terminal::create(['toda_id' => $other->id, 'name' => 'Leak Check Terminal', 'location' => $p(14.15, 121.15), 'geofence_radius_meters' => 50]);

        // One driver in each TODA, each waiting in a queue and with an application to vet.
        $drivers = [];
        foreach ([[$ownToda, Terminal::where('toda_id', $ownToda->id)->firstOrFail(), 'Own Toda Driver'], [$other, $otherTerminal, 'Leak Check Driver']] as $i => [$toda, $terminal, $name]) {
            $driver = User::factory()->role(UserRole::DRIVER)->create(['full_name' => $name]);
            DriverProfile::create(['user_id' => $driver->id, 'license_number' => 'QA11-'.$i, 'license_expiration_date' => now()->addYear(), 'verification_status' => 'SUBMITTED']);
            DriverTodaMembership::create(['driver_id' => $driver->id, 'toda_id' => $toda->id, 'body_number' => 'Q-'.$i, 'is_active' => false]);
            TerminalQueue::create(['terminal_id' => $terminal->id, 'driver_id' => $driver->id, 'queue_position' => 1, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);
            $drivers[] = $driver;
        }

        $this->actingAs($president);
        foreach (['/toda/queue', '/toda/vetting', '/toda/wallet', '/dashboard', '/dashboard/queue'] as $url) {
            $this->get($url)->assertOk()->assertDontSee('Leak Check');
        }
        $this->get('/toda/vetting')->assertSee('Own Toda Driver');
        $this->get("/toda/terminals/{$otherTerminal->id}")->assertForbidden();

        $pending = $this->actingAs($president, 'sanctum')->getJson('/api/v1/toda/drivers/pending')->assertOk();
        $this->assertSame([$drivers[0]->id], collect($pending->json())->pluck('driver_id')->all());
        // Another TODA's driver answers 404, so the president cannot even tell it exists.
        $this->postJson("/api/v1/toda/drivers/{$drivers[1]->id}/endorse", ['body_number' => 'Q-1'])->assertNotFound();
        $this->assertSame('SUBMITTED', $drivers[1]->driverProfile()->value('verification_status'));
    }
}
