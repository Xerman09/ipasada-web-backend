<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Announcement;
use App\Models\DriverTodaMembership;
use App\Models\Toda;
use App\Models\User;
use App\Services\AnnouncementService;
use App\Services\PushNotificationService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/** Phase 3: announcement banners and pushes. */
class AnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private array $pushedTo = [];

    private Toda $home;

    private Toda $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->home = Toda::firstOrFail();
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $this->other = Toda::create(['name' => 'Other TODA', 'code' => 'OTHER-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326)]);
        $this->pushedTo = [];
        $push = \Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('send')->andReturnUsing(function ($user) {
            $this->pushedTo[] = $user->full_name;

            return true;
        });
        $this->app->instance(PushNotificationService::class, $push);
    }

    private function user(UserRole $role, string $name, array $extra = []): User
    {
        return User::create(['full_name' => $name, 'phone_number' => '+6391100000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role, 'fcm_token' => 'tok-'.$this->n, ...$extra]);
    }

    private function driver(string $name, Toda $toda): User
    {
        $d = $this->user(UserRole::DRIVER, $name);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $toda->id, 'body_number' => 'B-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);

        return $d;
    }

    public function test_targeting_by_audience_toda_and_promo_opt_in(): void
    {
        $homeDriver = $this->driver('Home Driver', $this->home);
        $otherDriver = $this->driver('Other Driver', $this->other);
        $optedIn = $this->user(UserRole::PASSENGER, 'Promo Pia', ['notify_promos' => true]);
        $optedOut = $this->user(UserRole::PASSENGER, 'Quiet Quinn');
        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->actingAs($admin);

        $this->post('/admin/announcements', ['title' => 'Fiesta closure', 'body' => 'Rizal Ave is closed 2-6 PM.', 'audience' => 'DRIVERS', 'toda_id' => $this->home->id, 'kind' => 'INFO'])->assertRedirect();
        $this->post('/admin/announcements', ['title' => '10% off Sunday', 'body' => 'Fares are 10% off this Sunday.', 'audience' => 'PASSENGERS', 'kind' => 'PROMO'])->assertRedirect();
        $this->post('/admin/announcements', ['title' => 'App update', 'body' => 'Please update the app.', 'audience' => 'EVERYONE', 'kind' => 'INFO'])->assertRedirect();
        // Promos never go to drivers.
        $this->post('/admin/announcements', ['title' => 'Bad promo', 'body' => 'x', 'audience' => 'DRIVERS', 'kind' => 'PROMO'])->assertSessionHasErrors('kind');

        $titles = fn (User $u) => collect($this->actingAs($u, 'sanctum')->getJson('/api/v1/announcements')->assertOk()->json())->pluck('title')->sort()->values()->all();
        $this->assertSame(['App update', 'Fiesta closure'], $titles($homeDriver));
        $this->assertSame(['App update'], $titles($otherDriver));
        $this->assertSame(['10% off Sunday', 'App update'], $titles($optedIn));
        $this->assertSame(['App update'], $titles($optedOut));
    }

    public function test_dismissing_hides_a_banner_and_ended_or_scheduled_ones_do_not_show(): void
    {
        $pia = $this->user(UserRole::PASSENGER, 'Pia');
        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $live = Announcement::create(['title' => 'Live', 'body' => 'b', 'audience' => 'EVERYONE', 'kind' => 'INFO', 'starts_at' => now()->subHour(), 'created_by' => $admin->id]);
        Announcement::create(['title' => 'Later', 'body' => 'b', 'audience' => 'EVERYONE', 'kind' => 'INFO', 'starts_at' => now()->addDay(), 'created_by' => $admin->id]);
        Announcement::create(['title' => 'Over', 'body' => 'b', 'audience' => 'EVERYONE', 'kind' => 'INFO', 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDay(), 'created_by' => $admin->id]);

        $this->actingAs($pia, 'sanctum')->getJson('/api/v1/announcements')->assertJsonCount(1)->assertJsonPath('0.title', 'Live');
        $this->postJson("/api/v1/announcements/{$live->id}/dismiss")->assertOk();
        $this->postJson("/api/v1/announcements/{$live->id}/dismiss")->assertOk(); // twice is fine
        $this->getJson('/api/v1/announcements')->assertJsonCount(0);

        $this->actingAs($admin)->post("/admin/announcements/{$live->id}/end")->assertRedirect();
        $this->assertSame('ENDED', $live->fresh()->status());
    }

    public function test_the_push_goes_out_once_when_it_starts_to_recipients_only(): void
    {
        $this->driver('Home Driver', $this->home);
        $this->driver('Other Driver', $this->other);
        $this->user(UserRole::PASSENGER, 'Pia');
        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $a = Announcement::create(['title' => 'Queue rules', 'body' => 'New queue rules from Monday.', 'audience' => 'DRIVERS', 'toda_id' => $this->home->id, 'kind' => 'INFO',
            'starts_at' => now()->addMinutes(10), 'send_push' => true, 'created_by' => $admin->id]);
        $service = app(AnnouncementService::class);

        $this->assertSame(0, $service->sendDuePushes()); // not started yet
        $this->travel(11)->minutes();
        $this->assertSame(1, $service->sendDuePushes());
        $this->assertSame(0, $service->sendDuePushes()); // only once
        $this->assertSame(['Home Driver'], $this->pushedTo);
        $this->assertSame(1, $a->fresh()->push_count);
    }

    public function test_a_president_writes_only_to_their_own_drivers(): void
    {
        $this->driver('Home Driver', $this->home);
        $theirs = $this->driver('Other Driver', $this->other);
        $president = User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $this->home->id]);
        $this->actingAs($president);

        // Even if they try to reach everyone, it goes to their drivers as information.
        $this->post('/toda/announcements', ['title' => 'Meeting', 'body' => 'TODA meeting on Friday at 7 PM.', 'audience' => 'EVERYONE', 'kind' => 'PROMO'])->assertRedirect('/toda/announcements');
        $a = Announcement::firstOrFail();
        $this->assertSame(['DRIVERS', $this->home->id, 'INFO'], [$a->audience, $a->toda_id, $a->kind]);
        $this->actingAs($theirs, 'sanctum')->getJson('/api/v1/announcements')->assertJsonCount(0);

        $adminOne = Announcement::create(['title' => 'Admin', 'body' => 'b', 'audience' => 'EVERYONE', 'kind' => 'INFO', 'starts_at' => now(), 'created_by' => User::factory()->role(UserRole::ADMIN)->create()->id]);
        $this->actingAs($president)->post("/toda/announcements/{$adminOne->id}/end")->assertForbidden();
        $this->get('/admin/announcements')->assertForbidden();
    }
}
