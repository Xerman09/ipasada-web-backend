<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Jobs\SendRidePushJob;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DispatchService;
use App\Services\NoShowService;
use App\Services\PushNotificationService;
use App\Services\RidePushService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Pushes for a ride in progress, and which phone they go to. */
class RidePushTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    private User $driver;

    private User $passenger;

    private string $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila'));
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();

        $this->driver = $this->user('Juan Cruz', '01', UserRole::DRIVER, 'driver-phone');
        DriverProfile::create(['user_id' => $this->driver->id, 'license_number' => 'P1', 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $this->driver->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'P-1', 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $this->driver->id, 'plate_number' => '123-ABC', 'mtop_number' => 'M1', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C1', 'engine_number' => 'E1']);
        $this->passenger = $this->user('Ana Reyes', '02', UserRole::PASSENGER, 'passenger-phone');

        // FCM set up with a token already cached, so no key has to be made and signed.
        $this->credentials = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($this->credentials, json_encode(['client_email' => 'svc@example.test', 'private_key' => 'unused']));
        config(['services.fcm.project_id' => 'itrike-test', 'services.fcm.credentials' => $this->credentials]);
        Cache::put('fcm:access_token:'.md5('svc@example.test'), 'token');
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'ok'])]);
    }

    protected function tearDown(): void
    {
        @unlink($this->credentials);
        parent::tearDown();
    }

    private function user(string $name, string $n, UserRole $role, ?string $token): User
    {
        return User::create(['full_name' => $name, 'phone_number' => '+63901999990'.$n, 'password' => 'unused-password', 'role' => $role, 'fcm_token' => $token]);
    }

    private function booking(array $attributes = []): Booking
    {
        $p = $this->terminal->location;

        return Booking::create($attributes + ['toda_id' => $this->terminal->toda_id, 'passenger_id' => $this->passenger->id, 'trip_type' => 'IRIDE',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.02, $p->longitude, 4326),
            'pickup_address' => 'City Hall', 'calculated_fare' => 45, 'boarding_pin' => '1111', 'share_token' => Str::random(64), 'status' => 'PENDING']);
    }

    private function trip(): Trip
    {
        return Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id,
            'vehicle_id' => $this->driver->vehicles()->value('id'), 'trip_type' => 'IRIDE', 'status' => 'ASSIGNED']);
    }

    private function offer(Booking $booking): DispatchLog
    {
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id, 'queue_position' => 1, 'status' => 'OFFERED', 'joined_at' => now(), 'last_heartbeat_at' => now()]);

        return DispatchLog::create(['booking_id' => $booking->id, 'driver_id' => $this->driver->id, 'offered_at' => now()]);
    }

    /** @return list<array> the messages sent to FCM, oldest first */
    private function sent(): array
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), 'messages:send'))->map(fn ($pair) => $pair[0]['message'])->values()->all();
    }

    public function test_an_offer_reaches_the_driver_with_only_the_time_left_to_answer(): void
    {
        $offer = $this->offer($this->booking());
        $this->travel(5)->seconds();
        app(RidePushService::class)->offer($offer->fresh());

        [$message] = $this->sent();
        $this->assertSame('driver-phone', $message['token']);
        $this->assertSame('New ride · ₱45.00', $message['notification']['title']);
        $this->assertSame('Pick up at City Hall. Open the app now to answer.', $message['notification']['body']);
        $this->assertSame(['type' => 'RIDE_OFFER', 'offer_id' => $offer->id], $message['data']);
        $this->assertSame('high', $message['android']['priority']);
        $this->assertSame('15s', $message['android']['ttl']);
        $this->assertSame(['channel_id' => 'offers', 'tag' => 'ride-offer'], $message['android']['notification']);
        $this->assertSame(0, DB::table('user_notifications')->count());
    }

    public function test_an_answered_or_expired_offer_is_not_sent(): void
    {
        $offer = $this->offer($this->booking());
        $offer->update(['outcome' => 'DECLINED']);
        app(RidePushService::class)->offer($offer);

        $offer->update(['outcome' => null]);
        $this->travel(21)->seconds();
        app(RidePushService::class)->offer($offer->fresh());

        $this->assertSame([], $this->sent());
    }

    public function test_ride_pushes_wait_in_the_queue_and_need_a_phone(): void
    {
        Queue::fake();
        $booking = $this->booking();
        app(RidePushService::class)->noDriver($booking);
        Queue::assertPushed(SendRidePushJob::class, 1);

        $this->passenger->update(['fcm_token' => null]);
        app(RidePushService::class)->noDriver($booking->fresh());
        Queue::assertPushed(SendRidePushJob::class, 1);
    }

    public function test_the_passenger_hears_each_step_of_the_ride(): void
    {
        $booking = $this->booking();
        $trip = app(DispatchService::class)->acceptOffer($this->driver, $this->offer($booking));

        $this->actingAs($this->driver, 'sanctum');
        $this->postJson("/api/v1/driver/trips/{$trip->id}/arrive")->assertOk();
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/pickup", ['boarding_pin' => '1111'])->assertOk();
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff")->assertOk();

        $mine = array_values(array_filter($this->sent(), fn ($m) => $m['token'] === 'passenger-phone' && $m['data']['type'] === 'RIDE_UPDATE'));
        $this->assertSame(
            [['Your driver is on the way', 'Juan is coming to pick you up. Plate 123-ABC.'],
                ['Your driver is here', 'Please go to the pick-up point within 5 minutes.'],
                ['Your ride is finished', 'Total: ₱45.00. Open the app to rate your driver.']],
            array_map(fn ($m) => [$m['notification']['title'], $m['notification']['body']], $mine),
        );
        foreach ($mine as $m) {
            $this->assertSame(['type' => 'RIDE_UPDATE', 'booking_id' => $booking->id], $m['data']);
            $this->assertSame(['channel_id' => 'rides', 'tag' => 'ride-'.$booking->id], $m['android']['notification']);
            // The PIN is only ever shown inside the app.
            $this->assertStringNotContainsString('1111', json_encode($m));
        }
    }

    public function test_a_no_show_tells_the_passenger(): void
    {
        $trip = $this->trip();
        $booking = $this->booking(['trip_id' => $trip->id, 'status' => 'ACCEPTED', 'driver_arrived_at' => now()->subMinutes(6)]);
        app(NoShowService::class)->markNoShow($this->driver, $booking, $this->terminal->location, false);

        $this->assertContains('Your ride was cancelled', array_column(array_column($this->sent(), 'notification'), 'title'));
    }

    public function test_no_driver_found_is_sent_but_the_passengers_own_cancel_is_not(): void
    {
        $booking = $this->booking();
        $offer = $this->offer($booking);
        app(DispatchService::class)->cancelByPassenger($booking);
        $this->assertSame([], $this->sent());

        $offer->delete();
        TerminalQueue::query()->delete();
        $second = $this->booking();
        $offer = $this->offer($second);
        $this->travel(21)->seconds();
        app(DispatchService::class)->declineOffer($this->driver, $offer);

        $this->assertSame('CANCELLED', $second->fresh()->status);
        $this->assertSame(['No tricycle found'], array_column(array_column($this->sent(), 'notification'), 'title'));
    }

    public function test_someone_booked_by_a_dispatcher_is_not_pushed(): void
    {
        // The account on such a booking is the TODA's; the rider gets a text.
        app(RidePushService::class)->noDriver($this->booking(['contact_phone' => '+639019999909']));
        $this->assertSame([], $this->sent());
    }

    public function test_the_driver_is_never_told_about_an_sos(): void
    {
        $trip = $this->trip();
        $this->booking(['trip_id' => $trip->id, 'status' => 'BOARDED', 'boarded_at' => now()]);
        $at = $this->terminal->location;
        $this->actingAs($this->passenger, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/sos", ['latitude' => $at->latitude, 'longitude' => $at->longitude])->assertSuccessful();

        $this->assertNotContains('driver-phone', array_column($this->sent(), 'token'));
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $this->driver->id)->count());
    }

    public function test_pushes_follow_the_saved_language(): void
    {
        $this->passenger->update(['locale' => 'fil']);
        app(RidePushService::class)->noDriver($this->booking());

        $this->assertSame('Walang nahanap na tricycle', $this->sent()[0]['notification']['title']);
    }

    public function test_other_messages_use_the_channel_for_their_kind(): void
    {
        $push = app(PushNotificationService::class);
        $push->send($this->passenger, 'Hi', 'There', ['type' => 'TRIP_MESSAGE']);
        $push->send($this->passenger, 'Hi', 'There', ['type' => 'ANNOUNCEMENT']);
        $push->send($this->passenger, 'Hi', 'There');

        $sent = $this->sent();
        $this->assertSame(['rides', 'updates', 'updates'], array_map(fn ($m) => $m['android']['notification']['channel_id'], $sent));
        $this->assertSame(['high', 'normal', 'high'], array_map(fn ($m) => $m['android']['priority'], $sent));
        $this->assertArrayNotHasKey('data', $sent[2]);
    }

    public function test_a_phone_belongs_to_the_account_last_signed_in_on_it(): void
    {
        $next = $this->user('Ben Santos', '03', UserRole::PASSENGER, null);
        $this->actingAs($next, 'sanctum')->postJson('/api/v1/auth/fcm-token', ['fcm_token' => 'passenger-phone'])->assertOk();

        $this->assertSame('passenger-phone', $next->fresh()->fcm_token);
        $this->assertNull($this->passenger->fresh()->fcm_token);
        $this->assertSame('driver-phone', $this->driver->fresh()->fcm_token);
    }

    public function test_signing_out_of_an_old_phone_keeps_pushes_on_the_new_one(): void
    {
        $old = $this->passenger->createToken('old')->plainTextToken;
        $this->withToken($old)->postJson('/api/v1/auth/logout', ['fcm_token' => 'old-phone'])->assertOk();
        $this->assertSame('passenger-phone', $this->passenger->fresh()->fcm_token);

        $this->app['auth']->forgetGuards();
        $new = $this->passenger->createToken('new')->plainTextToken;
        $this->withToken($new)->postJson('/api/v1/auth/logout', ['fcm_token' => 'passenger-phone'])->assertOk();
        $this->assertNull($this->passenger->fresh()->fcm_token);
    }
}
