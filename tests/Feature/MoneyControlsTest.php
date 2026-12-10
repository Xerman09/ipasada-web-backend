<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\DriverWallet;
use App\Models\FareChangeRequest;
use App\Models\FareRule;
use App\Models\GatewayPayment;
use App\Models\MoneyAdjustment;
use App\Models\Payment;
use App\Models\PeakHourSchedule;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\User;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/** Phase 6: fare changes need an admin; wallet adjustments and refunds need a reason and, when large, a second admin. */
class MoneyControlsTest extends TestCase
{
    use RefreshDatabase;

    private Toda $toda;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->toda = Toda::firstOrFail();
    }

    private function president(): User
    {
        return User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $this->toda->id]);
    }

    private function admin(): User
    {
        return User::factory()->role(UserRole::ADMIN)->create();
    }

    private function fares(array $iride): array
    {
        $current = FareRule::where('toda_id', $this->toda->id)->get()->keyBy('trip_type');
        $row = fn ($t) => ['base_fare' => (float) ($current[$t]->base_fare ?? 15), 'base_distance_meters' => $current[$t]->base_distance_meters ?? 1000,
            'per_km_rate' => (float) ($current[$t]->per_km_rate ?? 5), 'night_differential_fee' => (float) ($current[$t]->night_differential_fee ?? 0), 'is_active' => 1];

        return ['fares' => ['IRIDE' => [...$row('IRIDE'), ...$iride], 'WERIDE' => $row('WERIDE')], 'note' => 'Ordinance 12'];
    }

    public function test_a_fare_change_waits_for_an_admin_and_becomes_history(): void
    {
        $before = (float) FareRule::where('toda_id', $this->toda->id)->where('trip_type', 'IRIDE')->value('base_fare');
        $president = $this->president();

        $this->actingAs($president)->put('/toda/fares', $this->fares(['base_fare' => $before + 5]))->assertSessionHas('status');
        $this->assertSame($before, (float) FareRule::where('toda_id', $this->toda->id)->where('trip_type', 'IRIDE')->value('base_fare'), 'fare must not change before approval');

        $request = FareChangeRequest::where('status', 'PENDING')->sole();
        $this->assertSame(['IRIDE'], array_keys($request->proposed), 'only the changed trip type is sent');
        $this->assertEquals($before, $request->previous['IRIDE']['base_fare']);

        // Sending the same fares again is a no-op; sending a different change replaces the pending one.
        $this->put('/toda/fares', $this->fares([]))->assertSessionHas('status', 'No changes to send: these are already your fares.');
        $this->put('/toda/fares', $this->fares(['base_fare' => $before + 6]));
        $this->assertSame('WITHDRAWN', $request->fresh()->status);
        $request = FareChangeRequest::where('status', 'PENDING')->sole();

        $this->get('/toda/fares')->assertOk()->assertSee('Waiting for the admin');
        $this->post("/admin/fare-changes/{$request->id}/approve")->assertForbidden();

        $this->actingAs($this->admin())->get('/admin/fare-changes')->assertOk()->assertSee($this->toda->code)->assertSee('Ordinance 12');
        $this->post("/admin/fare-changes/{$request->id}/approve", ['note' => 'OK per LGU'])->assertSessionHas('status');
        $this->assertSame($before + 6, (float) FareRule::where('toda_id', $this->toda->id)->where('trip_type', 'IRIDE')->value('base_fare'));
        $this->assertSame('APPROVED', $request->fresh()->status);
        $this->post("/admin/fare-changes/{$request->id}/approve")->assertSessionHasErrors('fare');

        $this->actingAs($president)->get('/toda/fares')->assertSee('Fare history')->assertSee('OK per LGU')->assertDontSee('Waiting for the admin');
    }

    public function test_peak_windows_and_rejections_and_withdrawals(): void
    {
        $president = $this->president();
        $peaks = PeakHourSchedule::count();
        $this->actingAs($president)->post('/toda/fares/peak-hours', ['day_of_week' => 1, 'start_time' => '06:00', 'end_time' => '09:00', 'multiplier' => 1.5]);
        $this->assertSame($peaks, PeakHourSchedule::count());
        $peak = FareChangeRequest::where('kind', 'PEAK_WINDOW')->sole();

        $this->actingAs($this->admin())->post("/admin/fare-changes/{$peak->id}/reject", ['note' => ''])->assertSessionHasErrors('note');
        $this->post("/admin/fare-changes/{$peak->id}/reject", ['note' => 'Too high for Monday'])->assertSessionHas('status');
        $this->assertSame('REJECTED', $peak->fresh()->status);
        $this->assertSame($peaks, PeakHourSchedule::count());

        $this->actingAs($president)->post('/toda/fares/peak-hours', ['day_of_week' => 1, 'start_time' => '06:00', 'end_time' => '09:00', 'multiplier' => 1.2]);
        $second = FareChangeRequest::where('status', 'PENDING')->sole();
        $this->actingAs($this->admin())->post("/admin/fare-changes/{$second->id}/approve");
        $this->assertSame($peaks + 1, PeakHourSchedule::count());

        // Withdraw, and another TODA's president cannot touch it.
        $this->actingAs($president)->put('/toda/fares', $this->fares(['per_km_rate' => 9]));
        $mine = FareChangeRequest::where('status', 'PENDING')->sole();
        $pt = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $other = Toda::create(['name' => 'Other', 'code' => 'OTH', 'lgu_municipality' => 'X',
            'boundary_polygon' => new Polygon([new LineString([$pt(14.1, 121.1), $pt(14.1, 121.2), $pt(14.2, 121.2), $pt(14.1, 121.1)], 4326)], 4326)]);
        $this->actingAs(User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $other->id]))
            ->post("/toda/fares/requests/{$mine->id}/withdraw")->assertForbidden();
        $this->actingAs($president)->post("/toda/fares/requests/{$mine->id}/withdraw")->assertSessionHas('status');
        $this->assertSame('WITHDRAWN', $mine->fresh()->status);
    }

    public function test_small_wallet_adjustments_apply_at_once_and_large_ones_need_a_second_admin(): void
    {
        $driver = User::factory()->role(UserRole::DRIVER)->create();
        $wallet = DriverWallet::create(['driver_id' => $driver->id, 'balance' => -20, 'is_locked' => true]);
        $a = $this->admin();
        $b = $this->admin();

        $this->actingAs($a)->post('/admin/adjustments', ['driver_id' => $driver->id, 'kind' => 'WALLET_CREDIT', 'amount' => 50, 'reason' => 'short'])->assertSessionHasErrors('reason');
        $this->post('/admin/adjustments', ['driver_id' => $driver->id, 'kind' => 'WALLET_CREDIT', 'amount' => 50, 'reason' => 'Commission charged twice on one trip'])->assertSessionHas('status');
        $wallet->refresh();
        $this->assertSame(30.0, (float) $wallet->balance);
        $this->assertFalse($wallet->is_locked);
        $this->assertDatabaseHas('wallet_transactions', ['wallet_id' => $wallet->id, 'type' => 'ADJUSTMENT', 'amount' => 50]);

        $this->post('/admin/adjustments', ['driver_id' => $driver->id, 'kind' => 'WALLET_DEBIT', 'amount' => 600, 'reason' => 'Cash-in was entered twice by mistake']);
        $big = MoneyAdjustment::where('status', 'PENDING')->sole();
        $this->assertSame(30.0, (float) $wallet->fresh()->balance, 'large amounts wait');

        $this->post("/admin/adjustments/{$big->id}/approve")->assertSessionHasErrors('adjustment');
        $this->assertSame('PENDING', $big->fresh()->status);

        $this->actingAs($b)->get('/admin/adjustments')->assertOk()->assertSee('Cash-in was entered twice by mistake')->assertSee('Approve and apply');
        $this->post("/admin/adjustments/{$big->id}/approve")->assertSessionHas('status');
        $wallet->refresh();
        $this->assertSame(-570.0, (float) $wallet->balance);
        $this->assertTrue($wallet->is_locked, 'a negative balance locks the wallet again');
        $this->assertSame($b->id, $big->fresh()->approved_by);
        $this->post("/admin/adjustments/{$big->id}/approve")->assertSessionHasErrors('adjustment');

        // The limit comes from configuration.
        SystemConfiguration::where('key', 'MONEY_APPROVAL_THRESHOLD')->update(['value' => '10000']);
        $this->post('/admin/adjustments', ['driver_id' => $driver->id, 'kind' => 'WALLET_CREDIT', 'amount' => 600, 'reason' => 'Reversing the duplicate debit']);
        $this->assertSame(30.0, (float) $wallet->fresh()->balance);

        $this->actingAs($this->president())->get('/admin/adjustments')->assertForbidden();
    }

    public function test_refunding_a_paid_fare_from_the_ride_page(): void
    {
        $terminal = Terminal::where('toda_id', $this->toda->id)->firstOrFail();
        $p = $terminal->location;
        $passenger = User::factory()->role(UserRole::PASSENGER)->create();
        $booking = Booking::create(['passenger_id' => $passenger->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326),
            'calculated_fare' => 40, 'boarding_pin' => '1111', 'share_token' => Str::random(64)]);
        $payment = Payment::create(['booking_id' => $booking->id, 'passenger_id' => $passenger->id, 'amount' => 40, 'payment_method' => 'GCASH', 'status' => 'PENDING']);
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/rides/{$booking->id}/refund", ['reason' => 'Driver never came but GCash was charged'])->assertSessionHasErrors('refund');

        $payment->update(['status' => 'PAID']);
        $this->get("/admin/rides/{$booking->id}")->assertOk()->assertSee('Refund');
        $this->post("/admin/rides/{$booking->id}/refund", ['reason' => 'Driver never came but GCash was charged', 'reference' => 'GC-123'])->assertSessionHas('status');
        $this->assertSame('REFUNDED', $payment->fresh()->status);
        $this->assertDatabaseHas('money_adjustments', ['payment_id' => $payment->id, 'kind' => 'PASSENGER_REFUND', 'status' => 'APPLIED', 'reference' => 'GC-123']);

        $this->post("/admin/rides/{$booking->id}/refund", ['reason' => 'Trying to refund it a second time'])->assertSessionHasErrors('refund');
        $this->get("/admin/rides/{$booking->id}")->assertSee('was refunded');
    }

    /** Phase 33.4: a fare paid through the gateway is refunded through it, with the reason kept. */
    public function test_a_fare_paid_online_is_refunded_through_the_gateway(): void
    {
        config(['services.payments.paymongo' => ['secret_key' => 'sk_test_pm', 'webhook_secret' => 'whsk_pm']]);
        Http::fake(['api.paymongo.com/v1/refunds' => Http::sequence()
            ->push(['errors' => [['detail' => 'The payment is too old to refund.']]], 400)
            ->push(['data' => ['id' => 'ref_pm_9']])]);
        $terminal = Terminal::where('toda_id', $this->toda->id)->firstOrFail();
        $p = $terminal->location;
        $passenger = User::factory()->role(UserRole::PASSENGER)->create();
        $booking = Booking::create(['passenger_id' => $passenger->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326),
            'calculated_fare' => 40, 'boarding_pin' => '1111', 'share_token' => Str::random(64)]);
        $payment = Payment::create(['booking_id' => $booking->id, 'passenger_id' => $passenger->id, 'amount' => 40, 'payment_method' => 'GCASH', 'status' => 'PAID', 'paid_at' => now()]);
        $online = GatewayPayment::create(['gateway' => 'paymongo', 'purpose' => 'RIDE', 'payable_type' => $payment->getMorphClass(), 'payable_id' => $payment->id,
            'method' => 'GCASH', 'amount' => 40, 'status' => 'PAID', 'checkout_ref' => 'cs_r', 'payment_ref' => 'pay_r', 'paid_at' => now()]);
        $admin = $this->admin();

        $this->actingAs($admin)->get("/admin/rides/{$booking->id}")->assertSee('back to the passenger', false)->assertSee('through Paymongo');

        // The gateway refuses: nothing changes and the admin sees why.
        $this->post("/admin/rides/{$booking->id}/refund", ['reason' => 'Charged twice for the same ride'])->assertSessionHasErrors('refund');
        $this->assertSame(['PAID', 'PAID'], [$payment->fresh()->status, $online->fresh()->status]);

        $this->post("/admin/rides/{$booking->id}/refund", ['reason' => 'Charged twice for the same ride'])->assertSessionHas('status');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/refunds') && $r['data']['attributes']['payment_id'] === 'pay_r'
            && $r['data']['attributes']['amount'] === 4000 && $r['data']['attributes']['notes'] === 'Charged twice for the same ride');
        $this->assertSame(['REFUNDED', 'REFUNDED'], [$payment->fresh()->status, $online->fresh()->status]);
        $this->assertDatabaseHas('gateway_refunds', ['gateway_payment_id' => $online->id, 'amount' => 40, 'refund_ref' => 'ref_pm_9',
            'reason' => 'Charged twice for the same ride', 'created_by' => $admin->id]);
        $this->get("/admin/rides/{$booking->id}")->assertSee('sent back to GCash through Paymongo')->assertSee('ref_pm_9');
    }
}
