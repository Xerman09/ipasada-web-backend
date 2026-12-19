<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\FraudFlag;
use App\Models\LostItem;
use App\Models\Referral;
use App\Models\SupportTicket;
use App\Models\SystemActivityLog;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\User;
use App\Models\UserConsent;
use App\Models\Vehicle;
use App\Services\FraudScanService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Phase 7: fraud flags with review, and lost and found. */
class SafetyAndFraudTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
    }

    private function booking(User $passenger, ?User $driver = null, string $status = 'COMPLETED', int $risk = 0): Booking
    {
        $vehicle = $driver ? (Vehicle::where('driver_id', $driver->id)->value('id') ?? Vehicle::create(['driver_id' => $driver->id, 'plate_number' => 'P-'.Str::random(5), 'mtop_number' => 'M'.Str::random(5),
            'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.Str::random(6), 'engine_number' => 'E'.Str::random(6)])->id) : null;
        $trip = $driver ? Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $driver->id, 'vehicle_id' => $vehicle,
            'trip_type' => 'IRIDE', 'status' => 'COMPLETED', 'started_at' => now(), 'completed_at' => now()]) : null;
        $p = $this->terminal->location;

        return Booking::create(['trip_id' => $trip?->id, 'passenger_id' => $passenger->id, 'trip_type' => 'IRIDE', 'status' => $status,
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326),
            'pickup_address' => 'Plaza', 'calculated_fare' => 20, 'boarding_pin' => '1111', 'share_token' => Str::random(64), 'origin_risk_score' => $risk]);
    }

    private function trusted(User $user, string $fingerprint): void
    {
        DB::table('user_trusted_devices')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'device_fingerprint' => $fingerprint, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_scan_raises_each_kind_of_flag_once(): void
    {
        $driver = User::factory()->role(UserRole::DRIVER)->create();
        $passenger = User::factory()->role(UserRole::PASSENGER)->create();
        $other = User::factory()->role(UserRole::PASSENGER)->create();

        // A driver and a passenger on one phone; two passengers sharing a phone is fine.
        $this->trusted($driver, 'phone-A');
        $this->trusted($passenger, 'phone-A');
        $this->trusted($other, 'phone-B');
        $this->trusted(User::factory()->role(UserRole::PASSENGER)->create(), 'phone-B');

        for ($i = 0; $i < FraudScanService::PAIR_RIDES; $i++) {
            $this->booking($passenger, $driver);
        }
        for ($i = 0; $i < FraudScanService::RISKY_BOOKINGS; $i++) {
            $this->booking($other, null, 'CANCELLED', 80);
        }
        foreach (['location_mock_gps_blocked', 'queue_join_mock_gps_blocked', 'location_impossible_jump_blocked'] as $action) {
            SystemActivityLog::create(['user_id' => $driver->id, 'action' => $action]);
        }

        $scan = app(FraudScanService::class);
        $this->assertSame(4, $scan->scan());
        $this->assertSame(0, $scan->scan(), 'a second scan updates, it does not duplicate');

        $this->assertEqualsCanonicalizing(['SHARED_DEVICE', 'FREQUENT_PAIR', 'FAKE_GPS', 'HIGH_RISK_BOOKINGS'], FraudFlag::pluck('type')->all());
        $pair = FraudFlag::where('type', 'FREQUENT_PAIR')->sole();
        $this->assertSame([$driver->id, $passenger->id], [$pair->user_id, $pair->related_user_id]);
        $this->assertSame(['mock_gps' => 2, 'impossible_jumps' => 1], array_intersect_key(FraudFlag::where('type', 'FAKE_GPS')->sole()->evidence, ['mock_gps' => 0, 'impossible_jumps' => 0]));
        $this->assertTrue(FraudFlag::where('type', 'SHARED_DEVICE')->sole()->evidence['driver_and_passenger']);

        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $this->actingAs($admin)->get('/admin/fraud')->assertOk()
            ->assertSee('Several accounts on one phone')->assertSee($passenger->full_name)->assertSee('impossible-jump');

        // Dismiss the pair: it stays quiet at the same count and comes back when it grows.
        $this->post("/admin/fraud/{$pair->id}/review", ['decision' => 'DISMISSED', 'note' => ''])->assertSessionHasErrors('note');
        $this->post("/admin/fraud/{$pair->id}/review", ['decision' => 'DISMISSED', 'note' => 'Regular school run'])->assertSessionHas('status');
        $this->assertSame(0, $scan->scan());
        $this->assertSame('DISMISSED', $pair->fresh()->status);
        $this->booking($passenger, $driver);
        $this->assertSame(1, $scan->scan());
        $this->assertSame('OPEN', $pair->fresh()->status);
        $this->assertSame('Regular school run', $pair->fresh()->review_note, 'the earlier note stays for the next admin');

        $gps = FraudFlag::where('type', 'FAKE_GPS')->sole();
        $this->post("/admin/fraud/{$gps->id}/review", ['decision' => 'ACTIONED', 'note' => 'Suspended 3 days'])->assertSessionHas('status');
        $this->assertSame('ACTIONED', $gps->fresh()->status);
        $this->post("/admin/fraud/{$gps->id}/review", ['decision' => 'DISMISSED', 'note' => 'again'])->assertSessionHasErrors('flag');

        $this->post('/admin/fraud/scan')->assertSessionHas('status');
        $this->actingAs(User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $this->terminal->toda_id]))->get('/admin/fraud')->assertForbidden();
    }

    /** Phase 38.6 */
    public function test_many_friends_signing_up_with_one_code_raises_a_flag(): void
    {
        $referrer = User::factory()->role(UserRole::PASSENGER)->create(['device_fingerprint' => 'phone-R']);
        $friends = User::factory()->role(UserRole::PASSENGER)->count(FraudScanService::REFERRAL_SIGNUPS)->create();
        foreach ($friends as $i => $friend) {
            if ($i < 2) {
                $friend->update(['device_fingerprint' => 'phone-R']);
            }
            Referral::create(['referrer_id' => $referrer->id, 'referred_id' => $friend->id, 'status' => $i === 0 ? 'REWARDED' : 'PENDING']);
        }
        // Fewer than the limit, or long ago: no flag.
        $quiet = User::factory()->role(UserRole::PASSENGER)->create();
        Referral::create(['referrer_id' => $quiet->id, 'referred_id' => User::factory()->role(UserRole::PASSENGER)->create()->id, 'status' => 'PENDING']);

        $scan = app(FraudScanService::class);
        $this->assertSame(2, $scan->scan());   // and the shared-phone check sees three accounts on phone-R
        $this->assertEqualsCanonicalizing(['REFERRAL_BURST', 'SHARED_DEVICE'], FraudFlag::pluck('type')->all());
        $flag = FraudFlag::where('type', 'REFERRAL_BURST')->sole();
        $this->assertSame($referrer->id, $flag->user_id);
        $this->assertSame(['signups' => 5, 'rewarded' => 1, 'same_phone' => 2], array_intersect_key($flag->evidence, ['signups' => 0, 'rewarded' => 0, 'same_phone' => 0]));

        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create())->get('/admin/fraud')->assertOk()
            ->assertSee('Many friends signed up with one code')->assertSee('2 on the referrer’s own phone');

        // Older than the window: no new flag for that code.
        $flag->delete();
        $this->travel(FraudScanService::WINDOW_DAYS + 1)->days();
        $scan->scan();
        $this->assertFalse(FraudFlag::where('type', 'REFERRAL_BURST')->exists());
    }

    /** VULN-008: sign-ups that each report a new phone ID still share the network they came from. */
    public function test_many_sign_ups_from_one_ip_raise_a_flag_even_with_different_phone_ids(): void
    {
        $signUp = function (string $ip, string $phoneId): User {
            $user = User::factory()->role(UserRole::PASSENGER)->create(['device_fingerprint' => $phoneId]);
            UserConsent::create(['user_id' => $user->id, 'consent_type' => 'PRIVACY_POLICY', 'policy_version' => '1.1', 'ip_address' => $ip, 'consented_at' => now()]);

            return $user;
        };
        for ($i = 0; $i < FraudScanService::SIGNUP_IP_ACCOUNTS; $i++) {
            $signUp('203.0.113.7', "android:Pixel:fake-{$i}");
        }
        // Fewer from another network: no flag. A later re-acceptance from the busy IP is not a sign-up.
        for ($i = 0; $i < FraudScanService::SIGNUP_IP_ACCOUNTS - 1; $i++) {
            $signUp('198.51.100.2', "android:Pixel:real-{$i}");
        }
        $old = User::factory()->role(UserRole::PASSENGER)->create(['created_at' => now()->subMonth()]);
        UserConsent::create(['user_id' => $old->id, 'consent_type' => 'PRIVACY_POLICY', 'policy_version' => '1.2', 'ip_address' => '203.0.113.7', 'consented_at' => now()]);

        $scan = app(FraudScanService::class);
        $this->assertSame(1, $scan->scan());
        $flag = FraudFlag::sole();
        $this->assertSame('SIGNUP_BURST', $flag->type);
        $this->assertSame(5, $flag->count);
        $this->assertSame(5, $flag->evidence['phone_ids']);
        $this->assertNotContains($old->id, array_column($flag->evidence['accounts'], 'id'));
        $this->assertStringNotContainsString('203.0.113.7', json_encode($flag->evidence).$flag->signal_key);

        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create())->get('/admin/fraud')->assertOk()
            ->assertSee('Many sign-ups from one network')->assertSee('reporting 5 different phones');

        // Older than the window: no new flag.
        $flag->delete();
        $this->travel(FraudScanService::WINDOW_DAYS + 1)->days();
        $this->assertSame(0, $scan->scan());
    }

    public function test_a_lost_item_report_is_tracked_until_returned(): void
    {
        $driver = User::factory()->role(UserRole::DRIVER)->create();
        $passenger = User::factory()->role(UserRole::PASSENGER)->create();
        $ride = $this->booking($passenger, $driver);

        Sanctum::actingAs($passenger);
        $this->postJson('/api/v1/me/support-tickets', ['category' => 'LOST_ITEM', 'booking_id' => $ride->id, 'message' => 'Naiwan ko ang itim na payong sa upuan.'])->assertCreated();
        $item = LostItem::sole();
        $this->assertSame(['REPORTED', $driver->id, $this->terminal->toda_id], [$item->status, $item->driver_id, $item->toda_id]);

        // Other requests are not lost items.
        $this->postJson('/api/v1/me/support-tickets', ['category' => 'PAYMENT', 'message' => 'I was charged twice for one ride.'])->assertCreated();
        $this->assertSame(1, LostItem::count());

        $president = User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $this->terminal->toda_id]);
        $this->actingAs($president)->get('/toda/lost-items')->assertOk()->assertSee('itim na payong');
        $this->post("/toda/lost-items/{$item->id}", ['status' => 'FOUND'])->assertSessionHasErrors('note');
        $this->post("/toda/lost-items/{$item->id}", ['status' => 'FOUND', 'note' => 'Claim it at the Poblacion terminal'])->assertSessionHas('status');
        $this->assertSame('IN_PROGRESS', SupportTicket::where('category', 'LOST_ITEM')->value('status'));

        $this->actingAs(User::factory()->role(UserRole::ADMIN)->create())->post("/admin/lost-items/{$item->id}", ['status' => 'RETURNED'])->assertSessionHas('status');
        $item->refresh();
        $this->assertSame('RETURNED', $item->status);
        $this->assertNotNull($item->closed_at);
        $this->assertSame('RESOLVED', SupportTicket::where('category', 'LOST_ITEM')->value('status'));
        $this->post("/admin/lost-items/{$item->id}", ['status' => 'FOUND', 'note' => 'again'])->assertSessionHasErrors('item');
        $this->get('/admin/lost-items?show=closed')->assertSee('Returned');

        // Another TODA's president cannot see or change it.
        $other = User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => Toda::where('id', '!=', $this->terminal->toda_id)->value('id') ?? $this->terminal->toda_id]);
        if ($other->toda_id !== $this->terminal->toda_id) {
            $this->actingAs($other)->get('/toda/lost-items?show=closed')->assertDontSee('itim na payong');
            $this->post("/toda/lost-items/{$item->id}", ['status' => 'FOUND', 'note' => 'x'])->assertForbidden();
        }
    }

    public function test_a_driver_reporting_a_found_item_names_the_passenger(): void
    {
        $driver = User::factory()->role(UserRole::DRIVER)->create();
        $passenger = User::factory()->role(UserRole::PASSENGER)->create();
        $ride = $this->booking($passenger, $driver);

        Sanctum::actingAs($driver);
        $this->postJson('/api/v1/me/support-tickets', ['category' => 'LOST_ITEM', 'booking_id' => $ride->id, 'message' => 'Passenger left a blue wallet.'])->assertCreated();
        $item = LostItem::sole();
        $this->assertSame(['FOUND', $passenger->id], [$item->status, $item->passenger_id]);

        $this->postJson('/api/v1/me/support-tickets', ['category' => 'LOST_ITEM', 'message' => 'Someone left a cap, not sure which ride.'])->assertCreated();
        $this->assertSame(1, LostItem::count(), 'without the ride there is no passenger to tell');
    }
}
