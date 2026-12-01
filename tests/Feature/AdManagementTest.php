<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AdCampaign;
use App\Models\Advertiser;
use App\Models\Toda;
use App\Models\User;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Phase 12: advertisers and ad campaigns, approved by a second admin. */
class AdManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $writer;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        Storage::fake('public');
        $this->writer = User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'MARKETING']);
        $this->reviewer = User::factory()->role(UserRole::ADMIN)->create();
    }

    private function advertiser(array $attrs = []): Advertiser
    {
        return Advertiser::create($attrs + ['business_name' => 'Kapehan sa Kanto', 'is_active' => true]);
    }

    private function form(Advertiser $a, array $over = []): array
    {
        return $over + [
            'advertiser_id' => $a->id, 'name' => 'December coffee', 'title' => 'Free pandesal with any coffee',
            'body' => 'Until Dec 31.', 'image' => UploadedFile::fake()->image('ad.jpg', 1200, 600)->size(200),
            'cta_type' => 'LINK', 'cta_value' => 'https://example.ph/kapehan', 'placements' => ['RIDE_HOME', 'TRIP_DONE'],
            'starts_on' => today()->toDateString(), 'ends_on' => today()->addDays(14)->toDateString(),
            'daily_cap' => 3, 'priority' => 2,
        ];
    }

    private function draft(array $over = []): AdCampaign
    {
        $this->actingAs($this->writer)->post('/admin/ads', $this->form($this->advertiser(), $over))->assertRedirect();

        return AdCampaign::latest()->firstOrFail();
    }

    public function test_advertisers_are_added_and_edited(): void
    {
        $this->actingAs($this->writer)->post('/admin/ads/advertisers', ['business_name' => '  Aling Nena Bakery ', 'phone' => '0917 123 4567', 'email' => 'nena@example.ph'])
            ->assertRedirect('/admin/ads/advertisers');
        $a = Advertiser::firstOrFail();
        $this->assertSame('Aling Nena Bakery', $a->business_name);
        $this->assertTrue($a->is_active);

        $this->put("/admin/ads/advertisers/{$a->id}", ['business_name' => 'Aling Nena Bakery', 'phone' => '12345'])->assertSessionHasErrors('phone');
        $this->put("/admin/ads/advertisers/{$a->id}", ['business_name' => 'Aling Nena Bakery'])->assertRedirect();
        $this->assertFalse($a->fresh()->is_active, 'unticked means turned off');

        $this->assertDatabaseHas('system_activity_logs', ['action' => 'advertiser_created', 'model_id' => $a->id]);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'advertiser_updated', 'model_id' => $a->id]);
        $this->get('/admin/ads/advertisers')->assertOk()->assertSee('Aling Nena Bakery')->assertSee('Off');
    }

    public function test_a_campaign_is_saved_as_a_draft_with_its_image_and_targeting(): void
    {
        $toda = Toda::firstOrFail();
        $c = $this->draft(['toda_ids' => [$toda->id], 'towns' => [$toda->lgu_municipality], 'daily_start_time' => '07:00', 'daily_end_time' => '19:00']);

        $this->assertSame('DRAFT', $c->status);
        $this->assertSame(['RIDE_HOME', 'TRIP_DONE'], $c->placements);
        $this->assertSame([$toda->id], $c->toda_ids);
        $this->assertSame('07:00:00', $c->daily_start_time);
        Storage::disk('public')->assertExists($c->image_path);
        $this->get(route('ads.image', $c))->assertOk()->assertHeader('Cache-Control', 'max-age=86400, public');

        $this->get("/admin/ads/{$c->id}")->assertOk()->assertSee('Free pandesal with any coffee')->assertSee('Sponsored')->assertSee('7:00 AM to 7:00 PM')->assertSee('Send for approval');
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'ad_campaign_created', 'model_id' => $c->id]);
    }

    public function test_bad_content_is_refused(): void
    {
        $a = $this->advertiser();
        $this->actingAs($this->writer);
        $cases = [
            'cta_value' => ['cta_value' => 'http://example.ph'],
            'cta_value ' => ['cta_value' => 'https://bit.ly/abc'],
            'cta_value  ' => ['cta_type' => 'CALL', 'cta_value' => '12345'],
            'image' => ['image' => UploadedFile::fake()->image('small.png', 300, 150)],
            'image ' => ['image' => UploadedFile::fake()->create('ad.pdf', 50, 'application/pdf')],
            'placements' => ['placements' => []],
            'ends_on' => ['ends_on' => today()->subDay()->toDateString()],
            'daily_end_time' => ['daily_start_time' => '18:00', 'daily_end_time' => '08:00'],
            'title' => ['title' => str_repeat('x', 61)],
        ];
        foreach ($cases as $field => $over) {
            $this->post('/admin/ads', $this->form($a, $over))->assertSessionHasErrors(trim($field));
        }
        $this->post('/admin/ads', $this->form($a, ['cta_type' => 'CALL', 'cta_value' => '0917 123 4567']))->assertSessionHasNoErrors();
        $this->assertSame(1, AdCampaign::count());
    }

    public function test_a_second_admin_approves_and_it_goes_live(): void
    {
        $c = $this->draft();

        $this->post("/admin/ads/{$c->id}/submit")->assertSessionHasErrors('policy_confirmed');
        $this->post("/admin/ads/{$c->id}/submit", ['policy_confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertSame('PENDING', $c->fresh()->status);

        // The writer cannot approve their own ad.
        $this->post("/admin/ads/{$c->id}/approve", ['policy_checked' => 1])->assertSessionHasErrors('ad');
        $this->assertSame('PENDING', $c->fresh()->status);

        // The other admin sees it waiting in the menu and approves it.
        $this->actingAs($this->reviewer)->get('/admin/ads')->assertSee('1 ad is waiting for your approval');
        $this->post("/admin/ads/{$c->id}/approve")->assertSessionHasErrors('policy_checked');
        $this->post("/admin/ads/{$c->id}/approve", ['policy_checked' => 1])->assertSessionHasNoErrors();

        $c->refresh();
        $this->assertSame('LIVE', $c->state());
        $this->assertSame($this->reviewer->id, $c->reviewed_by);
        $this->assertNotNull($c->first_approved_at);
        $this->assertSame([$c->id], AdCampaign::live()->pluck('id')->all());
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'ad_campaign_approved', 'user_id' => $this->reviewer->id]);

        // Pause, resume, end.
        $this->post("/admin/ads/{$c->id}/pause")->assertSessionHasNoErrors();
        $this->assertSame(0, AdCampaign::live()->count());
        $this->post("/admin/ads/{$c->id}/resume")->assertSessionHasNoErrors();
        $this->post("/admin/ads/{$c->id}/end")->assertSessionHasNoErrors();
        $this->assertSame('ENDED', $c->fresh()->state());
        $this->get("/admin/ads/{$c->id}/edit")->assertRedirect("/admin/ads/{$c->id}");
        $this->delete("/admin/ads/{$c->id}")->assertSessionHasErrors('ad');
        $this->assertNotNull(AdCampaign::find($c->id));
    }

    public function test_rejection_needs_a_reason_and_it_can_be_fixed_and_resent(): void
    {
        $c = $this->draft();
        $this->post("/admin/ads/{$c->id}/submit", ['policy_confirmed' => 1]);

        $this->actingAs($this->reviewer)->post("/admin/ads/{$c->id}/reject", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post("/admin/ads/{$c->id}/reject", ['reason' => 'Says "guaranteed" savings.'])->assertSessionHasNoErrors();
        $this->assertSame('REJECTED', $c->fresh()->status);
        $this->actingAs($this->writer)->get("/admin/ads/{$c->id}")->assertSee('Why it was rejected')->assertSee('guaranteed');

        $this->post("/admin/ads/{$c->id}/submit", ['policy_confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertSame('PENDING', $c->fresh()->status);
        $this->assertNull($c->fresh()->review_note);
    }

    public function test_changing_an_approved_ad_sends_it_back_for_approval(): void
    {
        $c = $this->draft();
        $this->post("/admin/ads/{$c->id}/submit", ['policy_confirmed' => 1]);
        $this->actingAs($this->reviewer)->post("/admin/ads/{$c->id}/approve", ['policy_checked' => 1]);
        $oldImage = $c->fresh()->image_path;

        // Only the staff name changes: still live.
        $this->actingAs($this->writer)->get("/admin/ads/{$c->id}/edit")->assertOk()
            ->assertSee('If you change it, it goes back to draft')->assertSee('Free pandesal with any coffee')->assertSee('Ad policy');
        $form = $this->form($c->advertiser, ['image' => null, 'name' => 'Coffee (Dec)']);
        $this->actingAs($this->writer)->put("/admin/ads/{$c->id}", $form)->assertSessionHasNoErrors();
        $this->assertSame('LIVE', $c->fresh()->state());

        // The headline changes: back to draft, not showing, needs approval again.
        $this->put("/admin/ads/{$c->id}", array_merge($form, ['title' => 'Now 50% off everything']))->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame('DRAFT', $c->status);
        $this->assertNull($c->reviewed_by);
        $this->assertSame(0, AdCampaign::live()->count());
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'ad_campaign_updated', 'model_id' => $c->id]);

        // A new image replaces the old file.
        $this->put("/admin/ads/{$c->id}", array_merge($form, ['image' => UploadedFile::fake()->image('new.png', 1200, 600)]))->assertSessionHasNoErrors();
        Storage::disk('public')->assertMissing($oldImage);

        // Once approved, it can no longer be deleted (it is ended instead).
        $this->delete("/admin/ads/{$c->id}")->assertSessionHasErrors('ad');
    }

    public function test_a_draft_can_be_deleted_and_a_turned_off_advertiser_blocks_approval(): void
    {
        $c = $this->draft();
        $this->delete("/admin/ads/{$c->id}")->assertRedirect();
        $this->assertNull(AdCampaign::find($c->id));
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'ad_campaign_deleted', 'model_id' => $c->id]);

        $c = $this->draft();
        $this->post("/admin/ads/{$c->id}/submit", ['policy_confirmed' => 1]);
        $c->advertiser->update(['is_active' => false]);
        $this->actingAs($this->reviewer)->post("/admin/ads/{$c->id}/approve", ['policy_checked' => 1])->assertSessionHasErrors('ad');
        $this->assertSame('PENDING', $c->fresh()->status);

        // No image yet: cannot be sent.
        $noImage = $this->draft(['image' => null]);
        $this->post("/admin/ads/{$noImage->id}/submit", ['policy_confirmed' => 1])->assertSessionHasErrors('ad');
    }

    public function test_tabs_follow_the_dates(): void
    {
        $a = $this->advertiser();
        $make = fn (array $attrs) => AdCampaign::create($attrs + [
            'advertiser_id' => $a->id, 'name' => 'x', 'title' => 'x', 'placements' => ['ACCOUNT'],
            'starts_on' => today()->subDays(3), 'ends_on' => today()->addDays(3), 'status' => 'APPROVED',
        ]);
        $live = $make([]);
        $later = $make(['starts_on' => today()->addDay()]);
        $over = $make(['ends_on' => today()->subDay()]);
        $paused = $make(['status' => 'PAUSED']);

        $this->assertSame([$live->id], AdCampaign::inState('LIVE')->pluck('id')->all());
        $this->assertSame([$later->id], AdCampaign::inState('SCHEDULED')->pluck('id')->all());
        $this->assertSame([$over->id], AdCampaign::inState('ENDED')->pluck('id')->all());
        $this->assertSame([$paused->id], AdCampaign::inState('PAUSED')->pluck('id')->all());
        $this->assertSame('ENDED', $over->state());

        $this->actingAs($this->writer)->get('/admin/ads?tab=SCHEDULED')->assertOk()->assertSee('Approved, starts later');
    }
}
