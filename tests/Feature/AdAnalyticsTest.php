<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AdCampaign;
use App\Models\Advertiser;
use App\Models\LegalDocument;
use App\Models\Toda;
use App\Models\User;
use App\Services\AdAnalyticsService;
use App\Services\DataRetentionService;
use Database\Seeders\ContentSeeder;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Phase 14: ad counts, the fraud guard, the reports and the retention of raw events. */
class AdAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private AdCampaign $ad;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->travelTo(today()->setTime(12, 0));
        $advertiser = Advertiser::create(['business_name' => 'Kapehan sa Kanto', 'is_active' => true]);
        $this->ad = AdCampaign::create([
            'advertiser_id' => $advertiser->id, 'name' => 'December coffee', 'title' => 'Free pandesal', 'image_path' => 'ads/a.jpg',
            'cta_type' => 'LINK', 'cta_value' => 'https://example.ph', 'placements' => ['RIDE_HOME', 'TRIP_DONE'],
            'starts_on' => today()->subDays(5), 'ends_on' => today()->addDays(5), 'daily_cap' => 3, 'priority' => 2, 'status' => 'APPROVED',
        ]);
        $this->admin = User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'MARKETING']);
    }

    private function send(User $p, string $type, int $minutesAgo = 0, string $placement = 'RIDE_HOME', ?string $toda = null)
    {
        return $this->actingAs($p, 'sanctum')->postJson('/api/v1/ads/events', ['events' => [[
            'id' => (string) Str::uuid(), 'campaign_id' => $this->ad->id, 'type' => $type, 'placement' => $placement,
            'toda_id' => $toda, 'occurred_at' => now()->subMinutes($minutesAgo)->toIso8601String(),
        ]]])->assertOk();
    }

    private function passenger(): User
    {
        return User::factory()->role(UserRole::PASSENGER)->create(['notify_promos' => true]);
    }

    public function test_counts_reach_and_the_fraud_guard(): void
    {
        $toda = Toda::firstOrFail()->id;
        [$ana, $ben] = [$this->passenger(), $this->passenger()];

        // Ana: 4 views (one past the cap of 3), 3 taps in 5 minutes (only the first counts), a redraw.
        foreach ([60, 50, 40, 30] as $m) {
            $this->send($ana, 'VIEW', $m, 'RIDE_HOME', $toda);
        }
        $this->send($ana, 'TAP', 30, 'RIDE_HOME', $toda);
        $this->send($ana, 'TAP', 28, 'RIDE_HOME', $toda);
        $this->send($ana, 'TAP', 25, 'RIDE_HOME', $toda);
        // Ben: a view after the ride, a redraw 5 seconds later, then a hide.
        $this->send($ben, 'VIEW', 20, 'TRIP_DONE');
        $this->actingAs($ben, 'sanctum')->postJson('/api/v1/ads/events', ['events' => [[
            'id' => 'redraw', 'campaign_id' => $this->ad->id, 'type' => 'VIEW', 'placement' => 'TRIP_DONE', 'occurred_at' => now()->subMinutes(20)->addSeconds(5)->toIso8601String(),
        ]]]);
        $this->send($ben, 'HIDE', 19, 'TRIP_DONE');

        $this->artisan('itrike:ads:rollup')->assertSuccessful();
        $stats = app(AdAnalyticsService::class)->campaign($this->ad);

        $this->assertSame(4, $stats['totals']['views'], '3 for Ana (cap), 1 for Ben (redraw not counted)');
        $this->assertSame(1, $stats['totals']['taps']);
        $this->assertSame(2, $stats['totals']['blocked_taps']);
        $this->assertSame(1, $stats['totals']['hides']);
        $this->assertSame(2, $stats['totals']['reach']);
        $this->assertSame(25.0, $stats['totals']['ctr']);
        $this->assertSame(1, $stats['today']['capped'], 'Ana reached the daily limit');
        $this->assertSame(['RIDE_HOME', 'TRIP_DONE'], collect($stats['by_placement'])->pluck('placement')->sort()->values()->all());
        $this->assertContains('SPL-POB-01', collect($stats['by_area'])->pluck('toda')->all());

        // Rolling up again gives the same numbers; reach across days counts each person once.
        $this->artisan('itrike:ads:rollup')->assertSuccessful();
        $this->travel(1)->days();
        $this->send($ana, 'VIEW');
        $this->artisan('itrike:ads:rollup')->assertSuccessful();
        $stats = app(AdAnalyticsService::class)->campaign($this->ad);
        $this->assertSame(5, $stats['totals']['views']);
        $this->assertSame(2, $stats['totals']['reach']);
        $this->assertCount(2, $stats['by_day']);
    }

    public function test_campaign_page_overview_report_and_csv_hold_totals_only(): void
    {
        $p = User::factory()->role(UserRole::PASSENGER)->create(['notify_promos' => true, 'full_name' => 'Juana Dela Cruz']);
        $this->send($p, 'VIEW', 10);
        $this->send($p, 'TAP', 9);
        $this->actingAs($this->admin)->post('/admin/ads/stats/refresh')->assertRedirect();

        $this->get("/admin/ads/{$this->ad->id}")->assertOk()->assertSee('Results')->assertSee('Passengers reached')->assertSee('100.0%');
        $this->get('/admin/ads/overview')->assertOk()->assertSee('Live now')->assertSee('December coffee')->assertSee('Ending in 7 days');
        $this->get("/admin/ads/{$this->ad->id}/report")->assertOk()->assertSee('iPasada ad report')->assertSee('Print or save as PDF')->assertDontSee('Juana');

        $csv = $this->get("/admin/ads/{$this->ad->id}/report.csv")->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();
        $this->assertStringContainsString('"All days",1,1,1,100,0', $csv);
        $this->assertStringNotContainsString('Juana', $csv);
        $this->assertStringNotContainsString($p->phone_number, $csv);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'ad_report_downloaded', 'model_id' => $this->ad->id]);

        // Other staff roles cannot open ad results.
        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'SUPPORT']))->get('/admin/ads/overview')->assertForbidden();
    }

    public function test_unusual_tap_days_are_flagged(): void
    {
        $stats = DB::table('ad_daily_stats');
        foreach ([1, 2, 3, 4] as $i) {
            $stats->insert(['ad_campaign_id' => $this->ad->id, 'day' => today()->subDays($i)->toDateString(), 'placement' => 'RIDE_HOME', 'views' => 200, 'taps' => 5, 'hides' => 0, 'blocked_taps' => 0]);
        }
        $stats->insert(['ad_campaign_id' => $this->ad->id, 'day' => today()->toDateString(), 'placement' => 'RIDE_HOME', 'views' => 220, 'taps' => 60, 'hides' => 0, 'blocked_taps' => 3]);

        $spikes = app(AdAnalyticsService::class)->campaign($this->ad)['spikes'];
        $this->assertCount(1, $spikes);
        $this->assertSame(today()->toDateString(), $spikes[0]['day']);
        $this->actingAs($this->admin)->get("/admin/ads/{$this->ad->id}")->assertSee('Check for click fraud');
    }

    public function test_raw_events_go_after_90_days_but_the_daily_counts_stay(): void
    {
        $p = $this->passenger();
        $this->send($p, 'VIEW');
        $this->artisan('itrike:ads:rollup')->assertSuccessful();

        $this->travel(91)->days();
        $removed = app(DataRetentionService::class)->run();
        $this->assertSame(1, $removed['RETENTION_AD_EVENT_DAYS']);
        $this->assertSame(0, DB::table('ad_events')->count());
        $this->assertSame(1, app(AdAnalyticsService::class)->campaign($this->ad)['totals']['views']);
    }

    public function test_privacy_policy_draft_with_an_ads_section(): void
    {
        $this->seed(ContentSeeder::class);
        $this->artisan('itrike:ads:privacy-draft')->assertSuccessful();

        $draft = LegalDocument::where('doc', 'PRIVACY_POLICY')->where('status', 'DRAFT')->firstOrFail();
        $headings = collect($draft->sections)->pluck('heading');
        $this->assertSame('1.2', $draft->version);
        $this->assertSame('4. Ads in the app', $headings[3]);
        $this->assertSame('5. How long we keep it', $headings[4]);
        $this->assertSame(9, $headings->count());
        $this->assertSame('1.1', LegalDocument::where('doc', 'PRIVACY_POLICY')->where('status', 'PUBLISHED')->value('version'), 'nothing is published by the command');

        $this->artisan('itrike:ads:privacy-draft')->assertFailed(); // a draft already exists
    }
}
