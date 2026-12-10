<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AdCampaign;
use App\Models\AdInvoice;
use App\Models\Advertiser;
use App\Models\User;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Phase 33.8: advertisers pay per 1,000 views plus per tap, invoiced monthly in the portal. */
class AdBillingTest extends TestCase
{
    use RefreshDatabase;

    private string $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->travelTo(now()->startOfMonth()->addDays(2)->setTime(9, 0));
        $this->period = now()->subMonthNoOverflow()->format('Y-m');
    }

    private function campaign(Advertiser $a, string $name): AdCampaign
    {
        return AdCampaign::create([
            'advertiser_id' => $a->id, 'name' => $name, 'title' => $name, 'image_path' => 'ads/a.jpg', 'cta_type' => 'NONE',
            'placements' => ['RIDE_HOME'], 'starts_on' => now()->subMonths(2), 'ends_on' => now()->addMonth(), 'daily_cap' => 3, 'priority' => 2, 'status' => 'APPROVED',
        ]);
    }

    private function stats(AdCampaign $c, int $day, int $views, int $taps, int $blocked = 0): void
    {
        DB::table('ad_daily_stats')->insert(['ad_campaign_id' => $c->id, 'day' => $this->period.'-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT), 'placement' => 'RIDE_HOME',
            'views' => $views, 'taps' => $taps, 'hides' => 0, 'blocked_taps' => $blocked, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_monthly_invoices_charge_views_and_taps(): void
    {
        $kapehan = Advertiser::create(['business_name' => 'Kapehan sa Kanto', 'is_active' => true]);
        $panaderya = Advertiser::create(['business_name' => 'Panaderya Uno', 'is_active' => true, 'rate_per_1000_views' => 80, 'rate_per_tap' => 1]);
        $a1 = $this->campaign($kapehan, 'December coffee');
        $a2 = $this->campaign($kapehan, 'Rainy day promo');
        $this->stats($a1, 5, 20000, 80, 30);   // blocked taps are free
        $this->stats($a1, 10, 5000, 20);
        $this->stats($a2, 12, 4000, 20);
        $this->stats($this->campaign($panaderya, 'Pandesal'), 8, 10000, 50);
        DB::table('ad_daily_stats')->insert(['ad_campaign_id' => $a1->id, 'day' => now()->toDateString(), 'placement' => 'RIDE_HOME',
            'views' => 99999, 'taps' => 999, 'hides' => 0, 'blocked_taps' => 0, 'created_at' => now(), 'updated_at' => now()]);   // this month: not yet

        $admin = User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'FINANCE']);
        $this->actingAs($admin)->post('/admin/ad-invoices/generate', ['period' => now()->format('Y-m')])->assertSessionHasErrors('period');
        $this->post('/admin/ad-invoices/generate', ['period' => $this->period])->assertSessionHas('status', "2 invoices made for {$this->period}.");
        $this->post('/admin/ad-invoices/generate', ['period' => $this->period])->assertSessionHas('status');
        $this->assertSame(2, AdInvoice::count(), 'a month is invoiced once per advertiser');

        // Standard rates: ₱50 per 1,000 views and ₱2 per tap. 29,000 views + 120 taps = ₱1,450 + ₱240.
        $k = AdInvoice::where('advertiser_id', $kapehan->id)->firstOrFail();
        $this->assertSame([29000, 120, 1690.0], [$k->views, $k->taps, (float) $k->total]);
        $this->assertSame(2, $k->lines()->count());
        $this->assertSame("INV-{$this->period}-0001", $k->number);
        // Panaderya's own rates: 10,000 views at ₱80 per 1,000 + 50 taps at ₱1.
        $this->assertEquals(850, (float) AdInvoice::where('advertiser_id', $panaderya->id)->value('total'));

        $this->get('/admin/ad-invoices')->assertOk()->assertSee($k->number)->assertSee('₱2,540.00');
        $this->get("/admin/ad-invoices/{$k->id}")->assertOk()->assertSee('Kapehan sa Kanto')->assertSee('December coffee')
            ->assertSee('29,000 views at ₱50.00 per 1,000')->assertSee('₱1,690.00');

        $this->post("/admin/ad-invoices/{$k->id}/paid", ['paid_via' => 'BANK', 'payment_reference' => 'BPI-7781'])->assertSessionHas('status');
        $this->assertSame(['PAID', 'BANK'], [$k->fresh()->status, $k->fresh()->paid_via]);
        $this->post("/admin/ad-invoices/{$k->id}/void", ['reason' => 'Trying after payment'])->assertSessionHasErrors('invoice');

        $marketing = User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'SUPPORT']);
        $this->actingAs($marketing)->get('/admin/ad-invoices')->assertForbidden();
    }

    public function test_an_invoice_is_paid_by_gcash_through_the_gateway(): void
    {
        config(['services.payments.gateway' => 'paymongo', 'services.payments.paymongo' => ['secret_key' => 'sk_test_pm', 'webhook_secret' => 'whsk_pm']]);
        Http::fake(['api.paymongo.com/v1/checkout_sessions' => Http::response(['data' => ['id' => 'cs_inv', 'attributes' => ['checkout_url' => 'https://checkout.paymongo.com/cs_inv']]])]);
        $advertiser = Advertiser::create(['business_name' => 'Kapehan sa Kanto', 'is_active' => true]);
        $this->stats($this->campaign($advertiser, 'Coffee'), 3, 2000, 10);
        $this->artisan('itrike:ads:invoice', ['--period' => $this->period])->expectsOutputToContain('1 invoice(s) made')->assertSuccessful();
        $invoice = AdInvoice::firstOrFail();
        $this->assertEquals(120, (float) $invoice->total);

        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->actingAs($admin)->post("/admin/ad-invoices/{$invoice->id}/pay-link", ['method' => 'GCASH'])->assertSessionHas('pay_link', 'https://checkout.paymongo.com/cs_inv');
        $this->post("/admin/ad-invoices/{$invoice->id}/pay-link", ['method' => 'GCASH'])->assertSessionHas('pay_link');
        Http::assertSentCount(1);   // the open link is reused
        Http::assertSent(fn (HttpRequest $r) => $r['data']['attributes']['line_items'][0]['amount'] === 12000);

        $body = json_encode(['data' => ['attributes' => ['type' => 'checkout_session.payment.paid', 'data' => ['id' => 'cs_inv',
            'attributes' => ['payments' => [['id' => 'pay_inv', 'attributes' => ['amount' => 12000]]]]]]]]);
        $t = time();
        $this->call('POST', '/api/v1/payments/gateway/paymongo/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_PAYMONGO_SIGNATURE' => "t={$t},te=".hash_hmac('sha256', $t.'.'.$body, 'whsk_pm')], $body)->assertOk();

        $this->assertSame(['PAID', 'GCASH', 'pay_inv'], [$invoice->fresh()->status, $invoice->fresh()->paid_via, $invoice->fresh()->payment_reference]);
        $this->get("/admin/ad-invoices/{$invoice->id}")->assertSee('Paid')->assertSee('by GCash (ref. pay_inv)', false);
    }
}
