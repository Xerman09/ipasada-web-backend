<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\BookingDispatchUpdated;
use App\Events\DispatchOfferSent;
use App\Events\TerminalQueueUpdated;
use App\Events\TripStatusChanged;
use App\Models\Booking;
use App\Models\DispatchLog;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\PassengerProfile;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\DispatchService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Phase 27: more languages, display settings, and rides for passengers who need help. */
class InclusionTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    /** @var list<string> */
    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-05 14:00:00', 'Asia/Manila'));
        Event::fake([DispatchOfferSent::class, TerminalQueueUpdated::class, BookingDispatchUpdated::class, TripStatusChanged::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
    }

    protected function tearDown(): void
    {
        foreach ($this->redisKeys as $k) {
            Redis::del($k);
        }
        parent::tearDown();
    }

    private function driver(array $tags = []): User
    {
        $d = User::create(['full_name' => 'Driver '.++$this->n, 'phone_number' => '+6390070000'.str_pad((string) $this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'IN'.$this->n, 'verification_status' => 'APPROVED', 'assistance_tags' => $tags ?: null]);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => 'IN-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (500 + $this->n).'-INC', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n, 'is_active' => true]);
        TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => $this->n, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);

        return $d;
    }

    private function passenger(): User
    {
        $p = User::create(['full_name' => 'Lola Pacita', 'phone_number' => '+6390070000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $p->id, 'kyc_tier' => 'TIER_2_VERIFIED']);

        return $p;
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    private function book(User $passenger, array $extra = []): TestResponse
    {
        $t = $this->terminal->location;
        $key = (string) Str::uuid();
        $this->redisKeys[] = 'idempotency:booking:'.$passenger->id.':'.hash('sha256', $key);

        return $this->as($passenger)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', $extra + [
            'trip_type' => 'IRIDE', 'pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + 0.03, 'dropoff_longitude' => $t->longitude, 'payment_method' => 'CASH',
            'booker_latitude' => $t->latitude + 0.002, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 5, 'is_mock_gps' => false,
        ]);
    }

    public function test_languages_text_size_simple_mode_and_saved_help_are_preferences(): void
    {
        $p = $this->passenger();
        $this->as($p)->getJson('/api/v1/auth/me')->assertOk()
            ->assertJsonPath('preferences.text_size', 'NORMAL')
            ->assertJsonPath('preferences.simple_mode', false)
            ->assertJsonPath('preferences.assistance_needs', []);

        foreach (['ceb', 'ilo', 'fil', 'en'] as $locale) {
            $this->patchJson('/api/v1/me/preferences', ['locale' => $locale])->assertOk()->assertJsonPath('locale', $locale);
        }
        $this->patchJson('/api/v1/me/preferences', ['text_size' => 'XLARGE', 'simple_mode' => true, 'assistance_needs' => ['BAGGAGE', 'SENIOR', 'SENIOR']])->assertOk()
            ->assertJsonPath('text_size', 'XLARGE')
            ->assertJsonPath('simple_mode', true)
            ->assertJsonPath('assistance_needs', ['SENIOR', 'BAGGAGE']);
        $this->patchJson('/api/v1/me/preferences', ['assistance_needs' => []])->assertOk()->assertJsonPath('assistance_needs', []);
        $this->patchJson('/api/v1/me/preferences', ['text_size' => 'HUGE'])->assertJsonValidationErrors('text_size');
        $this->patchJson('/api/v1/me/preferences', ['assistance_needs' => ['JETPACK']])->assertJsonValidationErrors('assistance_needs.0');
        $this->patchJson('/api/v1/me/preferences', ['locale' => 'es'])->assertJsonValidationErrors('locale');

        // Drivers pick a language and a text size too.
        $driver = $this->driver();
        $this->as($driver)->getJson('/api/v1/driver/preferences')->assertOk()->assertExactJson(['locale' => 'en', 'text_size' => 'NORMAL']);
        $this->patchJson('/api/v1/driver/preferences', ['locale' => 'ceb'])->assertOk()->assertJsonPath('locale', 'ceb');
        $this->patchJson('/api/v1/driver/preferences', ['text_size' => 'LARGE'])->assertOk()->assertExactJson(['locale' => 'ceb', 'text_size' => 'LARGE']);
        $this->patchJson('/api/v1/driver/preferences', [])->assertJsonValidationErrors('locale');
    }

    public function test_a_passenger_who_needs_help_is_offered_to_a_tagged_driver_first(): void
    {
        $first = $this->driver();
        $tagged = $this->driver(['WHEELCHAIR', 'SENIOR']);
        $lola = $this->passenger();

        // A wheelchair takes the tricycle's room, so pooled rides are refused.
        $this->book($lola, ['trip_type' => 'WERIDE', 'assistance' => ['WHEELCHAIR']])->assertJsonValidationErrors('trip_type');
        $this->book($lola, ['assistance' => ['ROCKET']])->assertJsonValidationErrors('assistance.0');

        $res = $this->book($lola, ['assistance' => ['SENIOR', 'WHEELCHAIR']])->assertCreated()
            ->assertJsonPath('booking.assistance', ['WHEELCHAIR', 'SENIOR']);
        $booking = Booking::findOrFail($res->json('booking.id'));
        $offer = DispatchLog::where('booking_id', $booking->id)->sole();
        $this->assertSame($tagged->id, $offer->driver_id, 'the tagged driver gets it, though second in line');
        $this->assertSame('WAITING', TerminalQueue::where('driver_id', $first->id)->value('status'), 'the first driver keeps their place');

        $this->as($tagged)->getJson('/api/v1/driver/offers/current')->assertOk()
            ->assertJsonFragment(['key' => 'WHEELCHAIR', 'label' => 'Has a folded wheelchair'])
            ->assertJsonFragment(['key' => 'SENIOR', 'label' => 'Senior: help them get on']);
        Event::assertDispatched(DispatchOfferSent::class);
    }

    public function test_with_no_tagged_driver_the_first_in_line_still_gets_it_and_baggage_counts_as_bags(): void
    {
        $first = $this->driver();
        $this->driver(['SENIOR']);
        $res = $this->book($this->passenger(), ['assistance' => ['BAGGAGE']])->assertCreated()
            ->assertJsonPath('booking.has_baggage', true);
        $this->assertSame($first->id, DispatchLog::where('booking_id', $res->json('booking.id'))->value('driver_id'));
    }

    /** Phase 36.3 decision: a wheelchair ride waits a set time for a tagged driver, then anyone. */
    public function test_a_wheelchair_ride_waits_for_a_tagged_driver_then_goes_to_the_first_in_line(): void
    {
        $dispatch = app(DispatchService::class);
        $first = $this->driver(['SENIOR']);
        $tagged = $this->driver(['WHEELCHAIR']);
        TerminalQueue::where('driver_id', $tagged->id)->update(['status' => 'ON_TRIP']);   // tagged, but busy

        // No tagged driver in line: nobody is offered it yet, and the passenger is told why.
        $res = $this->book($this->passenger(), ['assistance' => ['WHEELCHAIR', 'SENIOR']])->assertCreated()
            ->assertJsonPath('dispatch.mode', 'SEARCHING')->assertJsonPath('dispatch.waiting_for_help', true);
        $booking = Booking::findOrFail($res->json('booking.id'));
        $this->assertSame(0, DispatchLog::where('booking_id', $booking->id)->count());
        $this->assertSame('WAITING', TerminalQueue::where('driver_id', $first->id)->value('status'));

        // The tagged driver comes back to the line: they get it at the next look, without the senior tag.
        $dispatch->expireStaleOffers();
        $this->assertSame(0, DispatchLog::where('booking_id', $booking->id)->count(), 'nothing changed yet');
        $this->travel(70)->seconds();
        TerminalQueue::where('driver_id', $tagged->id)->update(['status' => 'WAITING']);
        $dispatch->expireStaleOffers();
        $this->assertSame($tagged->id, DispatchLog::where('booking_id', $booking->id)->sole()->driver_id);

        // They pass on it and no other tagged driver is in line: it waits again until the 3 minutes are up.
        $dispatch->declineOffer($tagged, DispatchLog::where('booking_id', $booking->id)->sole());
        $this->assertSame('PENDING', $booking->fresh()->status);
        $this->assertSame(1, DispatchLog::where('booking_id', $booking->id)->count(), 'the untagged driver is not asked yet');
        $this->travel(120)->seconds();
        $dispatch->retryWaiting($booking);
        $this->assertSame($first->id, DispatchLog::where('booking_id', $booking->id)->whereNull('outcome')->sole()->driver_id, 'then the first in line');
    }

    public function test_the_wheelchair_wait_can_be_turned_off_and_is_skipped_when_the_toda_has_no_tagged_driver(): void
    {
        $first = $this->driver();
        $res = $this->book($this->passenger(), ['assistance' => ['WHEELCHAIR']])->assertCreated()
            ->assertJsonPath('dispatch.mode', 'OFFER_SENT');
        $this->assertSame($first->id, DispatchLog::where('booking_id', $res->json('booking.id'))->value('driver_id'), 'nobody to wait for');

        $tagged = $this->driver(['WHEELCHAIR']);
        TerminalQueue::where('driver_id', $tagged->id)->update(['status' => 'ON_TRIP']);
        SystemConfiguration::where('key', 'DISPATCH_WHEELCHAIR_WAIT_SECONDS')->update(['value' => '0']);
        $second = $this->driver();
        $res = $this->book($this->passenger(), ['assistance' => ['WHEELCHAIR']])->assertCreated();
        $this->assertSame($second->id, DispatchLog::where('booking_id', $res->json('booking.id'))->value('driver_id'), 'the wait is off');
    }

    public function test_the_toda_tags_its_drivers_and_dispatchers_can_book_help_for_callers(): void
    {
        $president = User::where('role', 'TODA_PRESIDENT')->firstOrFail();
        $driver = $this->driver();
        $profile = DriverProfile::where('user_id', $driver->id)->sole();

        $this->actingAs($president)->get("/toda/drivers/{$profile->id}/conduct")->assertOk()
            ->assertSee('Help this driver can give')->assertSee('Room for a folded wheelchair');
        $this->post("/toda/drivers/{$profile->id}/assistance", ['tags' => ['BAGGAGE', 'WHEELCHAIR']])->assertRedirect()->assertSessionHas('status');
        $this->assertSame(['WHEELCHAIR', 'BAGGAGE'], $profile->fresh()->assistance_tags);
        $this->post("/toda/drivers/{$profile->id}/assistance", ['tags' => ['FLYING']])->assertSessionHasErrors('tags.0');
        $this->post("/toda/drivers/{$profile->id}/assistance", [])->assertRedirect();
        $this->assertNull($profile->fresh()->assistance_tags);

        $this->get('/toda/book')->assertOk()->assertSee('Needs help')->assertSee('Senior, needs help getting on');

        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $res = $this->book($this->passenger(), ['assistance' => ['SENIOR']])->assertCreated();
        $this->actingAs($admin)->get("/admin/rides/{$res->json('booking.id')}")->assertOk()->assertSee('Senior, needs help getting on');
    }
}
