<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Controllers\Api\V1\PassengerAccountController;
use App\Models\Booking;
use App\Models\LostItem;
use App\Models\Payment;
use App\Models\Terminal;
use App\Models\User;
use App\Services\AccountErasureService;
use App\Services\DataRetentionService;
use App\Services\PushNotificationService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Phase 15: the notifications inbox, lost item status and refunds in ride history. */
class PassengerInboxTest extends TestCase
{
    use RefreshDatabase;

    private User $passenger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->passenger = User::factory()->role(UserRole::PASSENGER)->create(['fcm_token' => null]);
    }

    private function booking(): Booking
    {
        $p = Terminal::firstOrFail()->location;

        return Booking::create(['passenger_id' => $this->passenger->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326),
            'dropoff_address' => 'Public market', 'calculated_fare' => 40, 'boarding_pin' => '1111', 'share_token' => Str::random(64)]);
    }

    public function test_every_push_lands_in_the_inbox_even_without_a_phone_token(): void
    {
        $push = app(PushNotificationService::class);
        $push->send($this->passenger, 'Fare refunded', 'Your ₱40.00 fare was refunded.', ['type' => 'REFUND', 'booking_id' => 'b-1', 'secret' => 'x']);
        $this->travel(1)->minutes();
        $push->send($this->passenger, 'Lost item update', 'Good news: your item was found.', ['type' => 'LOST_ITEM', 'lost_item_id' => 'l-1']);
        $push->send(User::factory()->role(UserRole::PASSENGER)->create(), 'Someone else', 'Not yours.');

        $res = $this->actingAs($this->passenger, 'sanctum')->getJson('/api/v1/me/notifications')->assertOk();
        $res->assertJsonPath('unread', 2)->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.title', 'Lost item update')
            ->assertJsonPath('data.1.data', ['booking_id' => 'b-1'], 'only the ids the app needs');

        $this->postJson('/api/v1/me/notifications/read')->assertOk();
        $this->getJson('/api/v1/me/notifications')->assertJsonPath('unread', 0)->assertJsonPath('data.0.read', true);

        // Only the last 30 days are shown; the retention cleanup removes them after 90.
        $this->travel(31)->days();
        $this->getJson('/api/v1/me/notifications')->assertJsonCount(0, 'data');
        $this->travel(60)->days();
        $this->assertSame(3, app(DataRetentionService::class)->run()['RETENTION_NOTIFICATION_DAYS'], 'all three, including the other passenger');
    }

    public function test_drivers_have_an_inbox_too_and_erasing_an_account_clears_it(): void
    {
        $driver = User::factory()->role(UserRole::DRIVER)->create();
        app(PushNotificationService::class)->send($driver, 'Wallet credited', '₱50.00 was added to your wallet.', ['type' => 'WALLET_ADJUSTMENT']);
        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/me/notifications')->assertOk()->assertJsonPath('data.0.title', 'Wallet credited');

        app(PushNotificationService::class)->send($this->passenger, 'Hello', 'Hi.');
        app(AccountErasureService::class)->erase($this->passenger);
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $this->passenger->id)->count());
    }

    public function test_lost_items_show_their_status(): void
    {
        $ride = $this->booking();
        $mine = LostItem::create(['passenger_id' => $this->passenger->id, 'booking_id' => $ride->id, 'description' => 'Itim na payong', 'status' => 'FOUND', 'note' => 'Claim it at the Poblacion terminal']);
        LostItem::create(['passenger_id' => User::factory()->role(UserRole::PASSENGER)->create()->id, 'description' => 'Not mine']);

        $this->actingAs($this->passenger, 'sanctum')->getJson('/api/v1/me/lost-items')->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $mine->id)->assertJsonPath('0.status', 'FOUND')
            ->assertJsonPath('0.note', 'Claim it at the Poblacion terminal')
            ->assertJsonPath('0.ride.dropoff', 'Public market');

        $driver = User::factory()->role(UserRole::DRIVER)->create();
        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/me/lost-items')->assertForbidden();
    }

    public function test_a_refunded_ride_shows_the_refund_in_history_and_the_data_export(): void
    {
        $refunded = $this->booking();
        $this->booking();
        $payment = Payment::create(['booking_id' => $refunded->id, 'passenger_id' => $this->passenger->id, 'amount' => 40, 'payment_method' => 'GCASH', 'status' => 'PAID']);
        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $this->actingAs($admin)->post("/admin/rides/{$refunded->id}/refund", ['reason' => 'Driver never came but GCash was charged'])->assertSessionHas('status');

        $rows = collect($this->actingAs($this->passenger, 'sanctum')->getJson('/api/v1/passenger/bookings')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(40, (int) $rows[$refunded->id]['refund']['amount']);
        $this->assertNotNull($rows[$refunded->id]['refund']['refunded_at']);
        $this->assertCount(1, $rows->whereNotNull('refund'));

        // The refund push is in the inbox, and the export carries the refund too.
        $this->getJson('/api/v1/me/notifications')->assertJsonPath('data.0.type', 'REFUND')->assertJsonPath('data.0.data.booking_id', $refunded->id);
        $this->assertSame(40, (int) collect(PassengerAccountController::exportData($this->passenger)['rides'])->firstWhere('id', $refunded->id)['refund']['amount']);
        $this->assertSame('REFUNDED', $payment->fresh()->status);
    }
}
