<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\DispatchOfferSent;
use App\Events\TerminalQueueUpdated;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DispatchService;
use App\Services\SmsService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Phase 40.4: ride offers go by SMS to a driver whose app has lost signal, and a text back answers them. */
class SmsOfferTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    /** @var list<array{0: string, 1: string}> */
    private array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([DispatchOfferSent::class, TerminalQueueUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        config(['services.sms_inbound.secret' => 's3cret']);
        $this->mock(SmsService::class)->shouldReceive('send')->andReturnUsing(function (string $to, string $text) {
            $this->texts[] = [$to, $text];

            return true;
        });
    }

    private function driver(int $quietSeconds): User
    {
        $d = User::create(['full_name' => 'Pedro Cruz', 'phone_number' => '+639009300011', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'AB1', 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => '11', 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => '501-SMS', 'mtop_number' => 'M1', 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C1', 'engine_number' => 'E1', 'is_active' => true]);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => 1, 'status' => 'WAITING', 'joined_at' => now()->subHour(), 'last_heartbeat_at' => now()->subSeconds($quietSeconds)]);

        return $d;
    }

    private function book(): Booking
    {
        $t = $this->terminal->location;
        $before = Booking::pluck('id');
        $president = User::where('role', 'TODA_PRESIDENT')->firstOrFail();
        $this->actingAs($president)->post('/toda/book', [
            'channel' => 'WALK_IN', 'terminal_id' => $this->terminal->id,
            'dropoff_latitude' => $t->latitude + 0.006, 'dropoff_longitude' => $t->longitude, 'dropoff_address' => 'Municipal hall',
            'contact_name' => 'Nena Santos', 'contact_phone' => '0917 123 4567',
        ])->assertRedirect('/toda/book');
        $this->app['auth']->forgetGuards();

        return Booking::whereNotIn('id', $before)->firstOrFail();
    }

    private function text(string $message, string $from = '09009300011'): string
    {
        return (string) $this->postJson('/api/v1/sms/inbound', ['from' => $from, 'message' => $message], ['X-Webhook-Secret' => 's3cret'])->assertOk()->json('reply');
    }

    /** @return list<string> */
    private function textsTo(string $phone): array
    {
        return array_values(array_map(fn ($t) => $t[1], array_filter($this->texts, fn ($t) => $t[0] === $phone)));
    }

    public function test_an_offer_to_a_driver_without_signal_goes_by_sms_and_oo_takes_the_ride(): void
    {
        $pedro = $this->driver(quietSeconds: 300);
        $booking = $this->book();
        $offer = DispatchLog::where('booking_id', $booking->id)->firstOrFail();

        $this->assertNotNull($offer->sms_sent_at);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $offer->sms_code);
        $sent = $this->textsTo($pedro->phone_number);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString("OO {$offer->sms_code}", $sent[0]);
        $this->assertStringContainsString('Municipal hall', $sent[0]);
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'ride_offer_sent_by_sms']);

        // An SMS is slow: the offer is still open after the usual 20 seconds.
        $this->travel(60)->seconds();
        $this->assertSame(0, app(DispatchService::class)->expireStaleOffers());
        $this->assertNull($offer->fresh()->outcome);

        $this->assertStringContainsString('We could not find', $this->text('OO 0000'.($offer->sms_code === '0000' ? '1' : '')));
        $this->assertStringContainsString('The ride is yours. Pick up Nena Santos', $this->text("oo {$offer->sms_code}"));
        $this->assertSame('ACCEPTED', $booking->fresh()->status);
        $this->assertSame('ACCEPTED', $offer->fresh()->outcome);
        $this->assertStringContainsString('has ended', $this->text("OO {$offer->sms_code}"));
    }

    public function test_hindi_passes_and_the_sms_offer_times_out_after_its_longer_window(): void
    {
        $this->driver(quietSeconds: 300);
        $offer = DispatchLog::where('booking_id', $this->book()->id)->firstOrFail();
        $this->assertStringContainsString('You passed', $this->text("HINDI {$offer->sms_code}"));
        $this->assertSame('DECLINED', $offer->fresh()->outcome);

        // Another quiet driver's offer runs out only after the SMS window.
        TerminalQueue::query()->update(['status' => 'WAITING', 'last_heartbeat_at' => now()->subMinutes(5)]);
        $second = DispatchLog::where('booking_id', $this->book()->id)->firstOrFail();
        $this->travel(95)->seconds();
        $this->assertSame(1, app(DispatchService::class)->expireStaleOffers());
        $this->assertSame('TIMEOUT', $second->fresh()->outcome);
    }

    public function test_no_sms_while_the_app_has_signal_or_when_switched_off(): void
    {
        $pedro = $this->driver(quietSeconds: 5);
        $offer = DispatchLog::where('booking_id', $this->book()->id)->firstOrFail();
        $this->assertNull($offer->sms_sent_at);
        $this->assertSame([], $this->textsTo($pedro->phone_number));
        // A reply word from a number that is not a driver is just a booking text.
        $this->assertStringContainsString('To book a tricycle', $this->text('OO 1234', '09181112222'));

        $offer->update(['outcome' => 'DECLINED']);
        Booking::query()->update(['status' => 'CANCELLED']);
        SystemConfiguration::where('key', 'DISPATCH_SMS_OFFER_AFTER_SECONDS')->update(['value' => '0']);
        TerminalQueue::query()->update(['status' => 'WAITING', 'last_heartbeat_at' => now()->subHour()]);
        $this->assertNull(DispatchLog::where('booking_id', $this->book()->id)->firstOrFail()->sms_sent_at);
        $this->assertSame([], $this->textsTo($pedro->phone_number));
    }
}
