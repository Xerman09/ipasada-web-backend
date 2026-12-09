<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DispatchMiss;
use App\Models\HelpArticle;
use App\Models\LegalDocument;
use App\Models\Toda;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\LegalContentService;
use App\Services\SmsService;
use App\Services\SystemHealthService;
use Database\Seeders\ContentSeeder;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Phase 10: Help center and legal editor, the "accept again" step, and System health. */
class ContentAndHealthTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class, ContentSeeder::class]);
        $this->admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
    }

    public function test_seeded_content_matches_what_the_apps_ship(): void
    {
        $this->getJson('/api/v1/content/faqs?app=passenger')->assertOk()->assertJsonCount(5, 'faqs')->assertJsonPath('faqs.0.q', 'What is the boarding PIN?');
        $this->getJson('/api/v1/content/faqs?app=driver')->assertOk()->assertJsonPath('faqs.0.q', 'How do I join my terminal queue?');
        $this->getJson('/api/v1/content/legal/terms')->assertOk()->assertJsonPath('document.version', '1.0')->assertJsonPath('document.effective', '29 November 2026');
        $this->getJson('/api/v1/content/legal/privacy')->assertOk()->assertJsonPath('document.version', '1.1');
        $this->getJson('/api/v1/content/legal/other')->assertNotFound();
    }

    public function test_admins_edit_help_center_questions(): void
    {
        $this->actingAs($this->admin)->get('/admin/content/faqs')->assertOk()->assertSee('What is the boarding PIN?');
        $this->post('/admin/content/faqs', ['app' => 'BOTH', 'question' => 'Can I pay with GCash?', 'answer' => 'Yes, pick GCash before you book.', 'sort_order' => 1, 'is_published' => '1'])->assertSessionHas('status');

        $this->getJson('/api/v1/content/faqs?app=passenger')->assertJsonPath('faqs.0.q', 'Can I pay with GCash?');
        $this->getJson('/api/v1/content/faqs?app=driver')->assertJsonPath('faqs.0.q', 'Can I pay with GCash?');

        $faq = HelpArticle::where('question', 'Can I pay with GCash?')->sole();
        $this->put("/admin/content/faqs/{$faq->id}", ['app' => 'PASSENGER', 'question' => 'Can I pay with GCash?', 'answer' => 'Yes.', 'sort_order' => 1]);
        $this->getJson('/api/v1/content/faqs?app=passenger')->assertJsonMissing(['q' => 'Can I pay with GCash?'], false); // hidden: is_published unticked
        $this->delete("/admin/content/faqs/{$faq->id}")->assertSessionHas('status');
        $this->assertNull($faq->fresh());

        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'SUPPORT']))->get('/admin/content/faqs')->assertForbidden();
    }

    public function test_publishing_a_new_version_asks_users_to_accept_again(): void
    {
        $passenger = User::factory()->role(UserRole::PASSENGER)->create();
        UserConsent::create(['user_id' => $passenger->id, 'consent_type' => 'PRIVACY_POLICY', 'policy_version' => '1.1', 'ip_address' => '127.0.0.1', 'consented_at' => now()->subDay()]);
        Sanctum::actingAs($passenger);
        $this->getJson('/api/v1/me/consents/pending')->assertOk()->assertJsonCount(0, 'pending');

        $this->actingAs($this->admin)->get('/admin/content/legal?doc=PRIVACY_POLICY')->assertOk()->assertSee('Live: version 1.1');
        $text = LegalDocument::where('doc', 'PRIVACY_POLICY')->sole()->sectionsText()."\n\n## 9. GPS retention\nWe keep trip GPS points for 180 days.";
        $draft = ['doc' => 'PRIVACY_POLICY', 'version' => '1.1', 'effective_on' => '2026-12-15', 'intro' => 'Intro.', 'sections_text' => $text, 'change_summary' => 'GPS points are now kept for 180 days.'];
        $this->post('/admin/content/legal/draft', $draft)->assertSessionHasErrors('version');
        $this->post('/admin/content/legal/draft', [...$draft, 'version' => '1.2', 'sections_text' => 'No heading line'])->assertSessionHasErrors('sections_text');
        $this->post('/admin/content/legal/draft', [...$draft, 'version' => '1.2'])->assertSessionHas('status');
        $v12 = LegalDocument::where('version', '1.2')->sole();
        $this->assertSame('DRAFT', $v12->status);
        $this->assertSame('9. GPS retention', last($v12->sections)['heading']);
        $this->getJson('/api/v1/content/legal/privacy')->assertJsonPath('document.version', '1.1'); // drafts are not live

        $this->post("/admin/content/legal/{$v12->id}/publish", ['confirm_version' => '9.9', 'requires_reaccept' => '1'])->assertSessionHasErrors('confirm_version');
        $this->post("/admin/content/legal/{$v12->id}/publish", ['confirm_version' => '1.2', 'requires_reaccept' => '1'])->assertSessionHas('status');
        $this->getJson('/api/v1/content/legal/privacy')->assertJsonPath('document.version', '1.2')->assertJsonPath('document.change_summary', 'GPS points are now kept for 180 days.');
        $this->assertSame('RETIRED', LegalDocument::where('doc', 'PRIVACY_POLICY')->where('version', '1.1')->value('status'));

        Sanctum::actingAs($passenger);
        $this->getJson('/api/v1/me/consents/pending')->assertJsonCount(1, 'pending')->assertJsonPath('pending.0.id', 'privacy');
        $this->postJson('/api/v1/me/consents/accept', ['docs' => ['privacy']])->assertOk()->assertJsonCount(0, 'pending');
        $this->assertDatabaseHas('user_consents', ['user_id' => $passenger->id, 'consent_type' => 'PRIVACY_POLICY', 'policy_version' => '1.2']);

        // New sign-ups record the published version.
        $this->assertSame('1.2', app(LegalContentService::class)->currentVersion('PRIVACY_POLICY'));

        // A typo-fix version without "ask again" does not prompt anyone.
        $this->actingAs($this->admin)->post('/admin/content/legal/draft', [...$draft, 'doc' => 'TERMS_OF_SERVICE', 'version' => '1.0.1', 'change_summary' => 'Typo fix.']);
        $t = LegalDocument::where('version', '1.0.1')->sole();
        $this->post("/admin/content/legal/{$t->id}/publish", ['confirm_version' => '1.0.1']);
        Sanctum::actingAs(User::factory()->role(UserRole::DRIVER)->create());
        $this->getJson('/api/v1/me/consents/pending')->assertJsonCount(1, 'pending'); // only the privacy policy (never accepted 1.2)
    }

    public function test_system_health_shows_scheduler_jobs_texts_and_webhooks(): void
    {
        Cache::forget(SystemHealthService::HEARTBEAT_KEY);
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\DetectRouteDeviationJob']), 'exception' => "RuntimeException: boom\n#0 trace", 'failed_at' => now()]);
        SmsService::recordFailure('code', '+639171234567', 500, 'Server error');
        $this->postJson('/api/v1/payments/webhook/gcash', ['event' => 'payment.paid'])->assertStatus(503);

        $this->actingAs($this->admin)->get('/admin/health')->assertOk()
            ->assertSee('Not running')->assertSee('DetectRouteDeviationJob')->assertSee('RuntimeException: boom')
            ->assertSee('Sign-in code to +63917***67')->assertSee('Provider not configured')
            ->assertDontSee('+639171234567');

        SystemHealthService::beat();
        $this->get('/admin/health')->assertSee('Running');

        // Phase 32.3: dispatch numbers by town and hour.
        $this->get('/admin/health')->assertSee('Dispatch, last 7 days')->assertSee('No rides in this period');
        $toda = Toda::firstOrFail();
        DispatchMiss::record($toda->id, DispatchMiss::NONE_WAITING);
        $this->get('/admin/health?town='.urlencode($toda->lgu_municipality))->assertOk()
            ->assertSee('1 rides asked for')->assertSee('1 found no driver (100%)')
            ->assertSee($toda->lgu_municipality)->assertSee(now()->format('g A'));

        $uuid = DB::table('failed_jobs')->value('uuid');
        $this->post("/admin/health/jobs/{$uuid}/forget")->assertSessionHas('status');
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'COMPLIANCE']))->get('/admin/health')->assertForbidden();
    }
}
