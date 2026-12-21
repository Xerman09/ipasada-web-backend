<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AppSeason;
use App\Models\SystemConfiguration;
use App\Models\Town;
use App\Models\User;
use Database\Seeders\AppSeasonSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Phase 44: which season the apps get and when, and the portal page. */
class SeasonsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, AppSeasonSeeder::class]);
        Town::ensure('San Pablo City');
        Town::ensure('Rizal');
    }

    private function admin(?string $staff = null): User
    {
        return User::create(['full_name' => 'Admin', 'phone_number' => '+639006019'.($staff ? '002' : '001'), 'password' => 'unused-password', 'role' => UserRole::ADMIN, 'staff_role' => $staff])->fresh();
    }

    /** The look the app shows on this day: the first in the list that includes it. */
    private function lookOn(string $day, ?string $town = null): ?string
    {
        $this->travelTo(Carbon::parse("{$day} 12:00", 'Asia/Manila'));
        $seasons = $this->getJson('/api/v1/app/season'.($town ? '?town='.urlencode($town) : ''))->assertOk()->json('seasons');

        return collect($seasons)->first(fn ($s) => $s['starts_on'] <= $day && $s['ends_on'] >= $day)['look'] ?? null;
    }

    /** @return array<string, mixed> */
    private function form(array $change = []): array
    {
        return $change + ['name' => 'San Pablo fiesta', 'look' => 'FIESTA', 'starts_on' => '2027-01-10', 'ends_on' => '2027-01-15', 'towns' => ['San Pablo City'],
            'greeting' => 'Happy fiesta, {town}!', 'banner_color' => '#FCE7F3', 'text_color' => '#831843', 'accent_light' => '#A21CAF', 'accent_dark' => '#F0ABFC'];
    }

    public function test_each_day_gets_the_right_season(): void
    {
        foreach ([
            '2026-12-21' => 'CHRISTMAS', '2026-12-26' => 'CHRISTMAS', '2026-12-27' => 'NEW_YEAR', '2026-12-31' => 'NEW_YEAR',
            '2027-01-03' => 'NEW_YEAR', '2027-01-05' => 'NEW_YEAR', '2027-01-06' => null, '2027-02-14' => 'VALENTINES',
            '2027-03-26' => 'HOLY_WEEK', '2027-03-29' => null, '2027-05-01' => 'SUMMER',
            // Two at once: the shorter one shows.
            '2027-06-07' => 'RAINY', '2027-06-12' => 'INDEPENDENCE', '2027-06-13' => 'RAINY', '2027-10-28' => 'UNDAS', '2027-11-03' => null,
            // Every year again, but not Holy Week: its dates are set each year.
            '2028-01-02' => 'NEW_YEAR', '2028-04-14' => 'SUMMER', '2030-12-25' => 'CHRISTMAS', '2028-03-26' => null,
        ] as $day => $look) {
            $this->assertSame($look, $this->lookOn($day), $day);
        }

        // Holy Week set inside summer wins too.
        AppSeason::where('code', 'HOLY_WEEK')->update(['starts_on' => '2028-04-09', 'ends_on' => '2028-04-16']);
        $this->assertSame('HOLY_WEEK', $this->lookOn('2028-04-14'));
    }

    public function test_the_season_changes_at_midnight_in_the_philippines(): void
    {
        // 11:59 PM on December 26 in Manila is still that day; the server clock runs on UTC.
        $this->travelTo(Carbon::parse('2026-12-26 23:59', 'Asia/Manila'));
        $this->assertSame('CHRISTMAS', collect($this->getJson('/api/v1/app/season')->json('seasons'))->firstWhere('ends_on', '2026-12-26')['look'] ?? null);
        $this->travelTo(Carbon::parse('2026-12-27 00:01', 'Asia/Manila'));
        $this->assertNull(collect($this->getJson('/api/v1/app/season')->json('seasons'))->firstWhere('look', 'CHRISTMAS'));
    }

    public function test_the_phone_gets_the_coming_weeks_so_it_works_without_signal(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 12:00', 'Asia/Manila'));
        $seasons = collect($this->getJson('/api/v1/app/season')->assertOk()->json('seasons'))->keyBy('look');

        $this->assertSame(['2026-11-15', '2026-12-26'], [$seasons['CHRISTMAS']['starts_on'], $seasons['CHRISTMAS']['ends_on']]);
        $this->assertSame(['2026-12-27', '2027-01-05'], [$seasons['NEW_YEAR']['starts_on'], $seasons['NEW_YEAR']['ends_on']]);
        $this->assertTrue($seasons->has('VALENTINES'));
        $this->assertFalse($seasons->has('SUMMER'), 'More than 90 days away.');
        $this->assertSame('Maligayang Pasko!', $seasons['CHRISTMAS']['greeting_fil']);
    }

    public function test_a_town_fiesta_wins_only_in_its_town(): void
    {
        $this->actingAs($this->admin())->post('/admin/seasons', $this->form(['starts_on' => '2026-12-20', 'ends_on' => '2026-12-29', 'repeats_yearly' => '1']))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('FIESTA', $this->lookOn('2026-12-21', 'San Pablo City'));
        $this->assertSame('Happy fiesta, San Pablo City!', $this->getJson('/api/v1/app/season?town=San+Pablo+City')->json('seasons.0.greeting'));
        $this->assertSame('FIESTA', $this->lookOn('2026-12-28', 'san pablo city'));
        $this->assertSame('CHRISTMAS', $this->lookOn('2026-12-21', 'Rizal'));
        $this->assertSame('CHRISTMAS', $this->lookOn('2026-12-21'));
    }

    public function test_switched_off_seasons_are_not_sent(): void
    {
        $christmas = AppSeason::where('code', 'CHRISTMAS')->firstOrFail();
        $this->actingAs($this->admin())->post("/admin/seasons/{$christmas->id}/toggle")->assertRedirect();
        $this->assertNull($this->lookOn('2026-12-21'));

        // Deploying again does not turn it back on.
        $this->seed(AppSeasonSeeder::class);
        $this->assertFalse($christmas->fresh()->is_active);
        $this->assertSame(8, AppSeason::count());

        SystemConfiguration::where('key', 'SEASONS_ENABLED')->update(['value' => '0']);
        $this->getJson('/api/v1/app/season')->assertOk()->assertExactJson(['seasons' => []]);
    }

    public function test_colors_that_are_hard_to_read_are_refused(): void
    {
        $this->actingAs($this->admin());
        foreach (['text_color' => '#FBCFE8', 'accent_light' => '#FACC15', 'accent_dark' => '#1E3A8A'] as $field => $color) {
            $this->post('/admin/seasons', $this->form([$field => $color]))->assertSessionHasErrors($field);
        }
        $this->post('/admin/seasons', $this->form(['accent_light' => 'red']))->assertSessionHasErrors('accent_light');
        $this->assertSame(8, AppSeason::count());

        // Every built-in look passes the same check.
        foreach (AppSeason::LOOKS as $look => [, $banner, $text, $light, $dark]) {
            $this->post('/admin/seasons', $this->form(['look' => $look, 'banner_color' => $banner, 'text_color' => $text, 'accent_light' => $light, 'accent_dark' => $dark]))->assertSessionHasNoErrors();
        }
    }

    public function test_mistakes_in_the_form_are_explained(): void
    {
        $this->actingAs($this->admin());
        $this->post('/admin/seasons', $this->form(['towns' => []]))->assertSessionHasErrors('towns');
        $this->post('/admin/seasons', $this->form(['ends_on' => '2027-01-09']))->assertSessionHasErrors('ends_on');
        $this->post('/admin/seasons', $this->form(['ends_on' => '2027-12-09']))->assertSessionHasErrors('ends_on');
        $this->post('/admin/seasons', $this->form(['look' => 'SUMMER', 'towns' => []]))->assertSessionHasErrors('greeting');
        $this->post('/admin/seasons', $this->form(['look' => 'HALLOWEEN']))->assertSessionHasErrors('look');
    }

    public function test_the_portal_page_lists_and_edits_seasons(): void
    {
        $this->travelTo(Carbon::parse('2027-04-10 12:00', 'Asia/Manila'));
        $summer = AppSeason::where('code', 'SUMMER')->firstOrFail();
        $this->actingAs($this->admin('MARKETING'))->get('/admin/seasons')->assertOk()->assertSee('Running now')->assertSee('Ended: set new dates')->assertSee('Dec 27, 2027 to Jan 5, 2028');
        $this->get("/admin/seasons?edit={$summer->id}")->assertOk()->assertSee('Edit “Summer”');
        $this->put("/admin/seasons/{$summer->id}", $this->form(['name' => 'Tag-init', 'look' => 'SUMMER', 'greeting' => 'Hot days', 'towns' => []]))->assertSessionHasNoErrors();

        $summer->refresh();
        $this->assertSame(['Tag-init', null, false], [$summer->name, $summer->towns, $summer->repeats_yearly]);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'season_updated']);

        $this->app['auth']->forgetGuards();
        $support = User::create(['full_name' => 'Support', 'phone_number' => '+639006019003', 'password' => 'unused-password', 'role' => UserRole::ADMIN, 'staff_role' => 'SUPPORT'])->fresh();
        $this->actingAs($support)->get('/admin/seasons')->assertForbidden();
    }
}
