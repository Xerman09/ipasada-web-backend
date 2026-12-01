<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AdCampaign;
use App\Models\Advertiser;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\User;
use App\Services\AccountErasureService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Phase 13: which ad a passenger sees in each spot, and the views, taps and hides they send. */
class AdServingTest extends TestCase
{
    use RefreshDatabase;

    private User $passenger;

    private Advertiser $advertiser;

    private array $inside;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->passenger = User::factory()->role(UserRole::PASSENGER)->create(['notify_promos' => true]);
        $this->advertiser = Advertiser::create(['business_name' => 'Kapehan sa Kanto', 'is_active' => true]);
        $t = Terminal::firstOrFail()->location;
        $this->inside = ['lat' => $t->latitude, 'lng' => $t->longitude];
    }

    private function ad(array $attrs = []): AdCampaign
    {
        return AdCampaign::create($attrs + [
            'advertiser_id' => $this->advertiser->id, 'name' => 'x', 'title' => 'Free pandesal', 'body' => 'Until Dec 31.',
            'image_path' => 'ads/a.jpg', 'cta_type' => 'LINK', 'cta_value' => 'https://example.ph',
            'placements' => ['RIDE_HOME', 'SEARCHING', 'TRIP_DONE', 'ACCOUNT'], 'starts_on' => today(), 'ends_on' => today()->addWeek(),
            'daily_cap' => 3, 'priority' => 2, 'status' => 'APPROVED',
        ]);
    }

    private function adFor(string $placement = 'RIDE_HOME', array $where = []): ?array
    {
        return $this->actingAs($this->passenger, 'sanctum')
            ->getJson('/api/v1/ads?'.http_build_query(['placement' => $placement] + $where))->assertOk()->json('ad');
    }

    private function send(array $events)
    {
        return $this->actingAs($this->passenger, 'sanctum')->postJson('/api/v1/ads/events', ['events' => $events]);
    }

    private function event(AdCampaign $c, string $type = 'VIEW', array $over = []): array
    {
        return $over + ['id' => (string) Str::uuid(), 'campaign_id' => $c->id, 'type' => $type, 'placement' => 'RIDE_HOME', 'occurred_at' => now()->toIso8601String()];
    }

    public function test_a_live_ad_is_served_with_what_the_app_needs(): void
    {
        $c = $this->ad();
        $ad = $this->adFor('RIDE_HOME', $this->inside);

        $this->assertSame($c->id, $ad['id']);
        $this->assertSame('Kapehan sa Kanto', $ad['sponsor']);
        $this->assertSame('Learn more', $ad['cta_label']);
        $this->assertSame('https://example.ph', $ad['cta_url']);
        $this->assertStringStartsWith('/ads/image/'.$c->id, $ad['image_path']);
        $this->assertSame(Toda::firstOrFail()->id, $ad['toda_id']);

        $c->update(['cta_type' => 'CALL', 'cta_value' => '0917 123 4567']);
        $this->assertSame('tel:09171234567', $this->adFor()['cta_url']);
    }

    public function test_only_live_approved_ads_in_this_spot_and_hours_are_served(): void
    {
        $this->ad(['status' => 'PENDING']);
        $this->ad(['status' => 'PAUSED']);
        $this->ad(['starts_on' => today()->addDay()]);
        $this->ad(['placements' => ['ACCOUNT']]);
        $this->ad(['image_path' => null]);
        $off = Advertiser::create(['business_name' => 'Off', 'is_active' => false]);
        $this->ad(['advertiser_id' => $off->id]);
        $this->assertNull($this->adFor());

        $this->travelTo(today()->setTime(10, 0));
        $morning = $this->ad(['daily_start_time' => '06:00:00', 'daily_end_time' => '09:00:00']);
        $this->assertNull($this->adFor());
        $morning->update(['daily_end_time' => '11:00:00']);
        $this->assertSame($morning->id, $this->adFor()['id']);

        $this->getJson('/api/v1/ads?placement=SOS')->assertUnprocessable();
        $driver = User::factory()->role(UserRole::DRIVER)->create();
        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/ads?placement=RIDE_HOME')->assertForbidden();
    }

    public function test_targeting_by_toda_or_town_follows_where_the_passenger_is(): void
    {
        $toda = Toda::firstOrFail();
        $c = $this->ad(['toda_ids' => [$toda->id]]);
        $this->assertSame($c->id, $this->adFor('RIDE_HOME', $this->inside)['id']);
        $this->assertNull($this->adFor('RIDE_HOME', ['lat' => 14.0, 'lng' => 120.0]), 'outside the TODA');
        $this->assertNull($this->adFor(), 'no location: only ads for everyone');

        $c->update(['toda_ids' => null, 'towns' => [$toda->lgu_municipality]]);
        $this->assertSame($c->id, $this->adFor('RIDE_HOME', $this->inside)['id']);
        $c->update(['towns' => ['Another Town']]);
        $this->assertNull($this->adFor('RIDE_HOME', $this->inside));
    }

    public function test_daily_cap_hide_for_today_and_priority(): void
    {
        $high = $this->ad(['priority' => 3, 'daily_cap' => 2]);
        $normal = $this->ad();
        $this->assertSame($high->id, $this->adFor()['id'], 'higher priority first');

        $this->send([$this->event($high), $this->event($high)])->assertOk()->assertJson(['saved' => 2]);
        $this->assertSame($normal->id, $this->adFor()['id'], 'cap of 2 reached');

        $this->send([$this->event($normal, 'HIDE')]);
        $this->assertNull($this->adFor(), 'hidden for today');

        $this->travel(1)->days();
        $this->assertSame($high->id, $this->adFor()['id'], 'a new day');
    }

    public function test_passengers_with_promos_off_see_ads_only_on_the_ride_tab(): void
    {
        $this->ad();
        $this->passenger->update(['notify_promos' => false]);
        $this->assertNotNull($this->adFor('RIDE_HOME'));
        foreach (['SEARCHING', 'TRIP_DONE', 'ACCOUNT'] as $p) {
            $this->assertNull($this->adFor($p));
        }
    }

    public function test_events_are_checked_and_never_counted_twice(): void
    {
        $c = $this->ad(['placements' => ['RIDE_HOME']]);
        $view = $this->event($c, 'VIEW', ['toda_id' => Toda::firstOrFail()->id]);

        $this->send([$view, $view])->assertOk()->assertJson(['saved' => 1]);
        $this->send([$view])->assertJson(['saved' => 0], 'a retried batch');
        $this->send([
            $this->event($c, 'TAP', ['placement' => 'ACCOUNT']),             // not one of its spots
            $this->event($c, 'TAP', ['occurred_at' => now()->subDays(3)->toIso8601String()]), // too old
            $this->event($c, 'TAP', ['campaign_id' => (string) Str::uuid()]), // no such ad
            $this->event($c, 'TAP'),
        ])->assertJson(['saved' => 1]);
        $this->send([$this->event($c, 'LIKE')])->assertUnprocessable();
        $this->send(array_fill(0, 51, $this->event($c)))->assertUnprocessable();

        $row = DB::table('ad_events')->where('client_event_id', $view['id'])->first();
        $this->assertSame('Sample Municipality', $row->town);
        $this->assertSame(2, DB::table('ad_events')->count());
    }

    public function test_erasing_an_account_keeps_the_counts_without_the_person(): void
    {
        $c = $this->ad();
        $this->send([$this->event($c)]);
        app(AccountErasureService::class)->erase($this->passenger);

        $this->assertSame(1, DB::table('ad_events')->count());
        $this->assertNull(DB::table('ad_events')->value('user_id'));
    }
}
