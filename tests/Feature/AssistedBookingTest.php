<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\DispatchOfferSent;
use App\Events\TerminalQueueUpdated;
use App\Models\Booking;
use App\Models\DestinationQrCode;
use App\Models\DispatchLog;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\FareOrdinance;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\Town;
use App\Models\TripLocationTrack;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\AssistedBookingService;
use App\Services\DataRetentionService;
use App\Services\DropoffFareService;
use App\Services\FareCalculatorService;
use App\Services\OtpService;
use App\Services\SmsService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/** Phase 21: booking for people without a smartphone — walk-ins, the TODA hotline, and texts. */
class AssistedBookingTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    private User $president;

    private MockInterface $sms;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([DispatchOfferSent::class, TerminalQueueUpdated::class]);
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
        $this->president = User::where('role', 'TODA_PRESIDENT')->firstOrFail();
        $this->sms = $this->mock(SmsService::class);
        $this->sms->shouldReceive('send')->andReturnTrue()->byDefault();
    }

    private function driver(?int $queuePosition = 1): User
    {
        $d = User::create(['full_name' => 'Pedro '.++$this->n.' Cruz', 'phone_number' => '+6390092000'.str_pad((string) (10 + $this->n), 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'AB'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => '1'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => (500 + $this->n).'-WLK', 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n, 'is_active' => true]);
        if ($queuePosition) {
            TerminalQueue::create(['terminal_id' => $this->terminal->id, 'driver_id' => $d->id, 'queue_position' => $queuePosition, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);
        }

        return $d;
    }

    private function walkIn(array $over = []): array
    {
        $t = $this->terminal->location;

        return $over + [
            'channel' => 'WALK_IN', 'terminal_id' => $this->terminal->id,
            'dropoff_latitude' => $t->latitude + 0.006, 'dropoff_longitude' => $t->longitude, 'dropoff_address' => 'Municipal hall',
            'contact_name' => 'Nena Santos', 'contact_phone' => '0917 123 4567', 'pickup_note' => 'Senior, with a cane',
        ];
    }

    public function test_a_dispatcher_books_for_a_walk_in_and_the_rider_gets_the_pin_by_text(): void
    {
        $pedro = $this->driver();
        $this->actingAs($this->president)->get('/toda/book')->assertOk()->assertSee('Book for someone without the app')->assertSee('Texts are not connected yet');

        $this->post('/toda/book', $this->walkIn())->assertRedirect('/toda/book')->assertSessionHas('status');
        $booking = Booking::where('booking_channel', 'WALK_IN')->firstOrFail();
        $this->assertSame('PENDING', $booking->status);
        $this->assertSame('+639171234567', $booking->contact_phone);
        $this->assertSame($this->president->id, $booking->booked_by);
        $this->assertSame('Walk-in riders · SPL-POB-01', $booking->passenger->full_name);
        $this->assertSame($this->terminal->name, $booking->pickup_address);
        $this->assertGreaterThan(0, (float) $booking->calculated_fare);
        $offer = DispatchLog::where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame($pedro->id, $offer->driver_id);
        $this->getJson('/toda/book/feed')->assertOk()->assertJsonPath('0.name', 'Nena Santos')->assertJsonPath('0.channel', 'Walk-in')->assertJsonPath('0.pin', $booking->boarding_pin);

        // The driver accepts: the rider's phone gets the driver, plate and PIN.
        $this->sms->shouldReceive('send')->once()->with('+639171234567', Mockery::on(fn ($m) => str_contains($m, 'Pedro (plate 501-WLK)') && str_contains($m, $booking->boarding_pin)))->andReturnTrue();
        $this->app['auth']->forgetGuards();
        $this->actingAs($pedro, 'sanctum')->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk();
        $this->assertSame('ACCEPTED', $booking->fresh()->status);

        // The driver sees the name the dispatcher typed, not the walk-in account.
        $this->getJson('/api/v1/driver/trips/current')->assertOk()
            ->assertJsonPath('trip.bookings.0.passenger.name', 'Nena')->assertJsonPath('trip.bookings.0.channel', 'WALK_IN')
            ->assertJsonPath('trip.bookings.0.pickup_note', 'Senior, with a cane');
        // No in-app chat with a rider who has no app.
        $this->postJson("/api/v1/bookings/{$booking->id}/messages", ['body' => 'Nandito na po ako'])->assertStatus(409);

        $this->assertDatabaseHas('system_activity_logs', ['action' => 'assisted_booking_created']);
    }

    /** Phase 39.3 */
    public function test_a_president_adds_dispatchers_who_only_book_rides(): void
    {
        $this->withoutVite();
        $this->driver();
        $this->actingAs($this->president)->get('/toda/dispatchers')->assertOk()->assertSee('No dispatchers yet');
        $body = ['full_name' => 'Lorna Reyes', 'phone_number' => '+639171230001', 'password' => 'Terminal2026', 'password_confirmation' => 'Terminal2026'];
        $this->post('/toda/dispatchers', ['password' => 'short'] + $body)->assertSessionHasErrors('password');
        $this->post('/toda/dispatchers', ['phone_number' => $this->president->phone_number] + $body)->assertSessionHasErrors('phone_number');
        $this->post('/toda/dispatchers', $body)->assertSessionHas('status');
        $lorna = User::where('phone_number', '+639171230001')->sole();
        $this->assertSame(UserRole::TODA_DISPATCHER, $lorna->role);
        $this->assertSame($this->president->toda_id, $lorna->toda_id);
        // The president's own walk-in booking.
        $this->post('/toda/book', $this->walkIn(['contact_name' => 'Booked by president']))->assertSessionHas('status');
        $this->get('/toda/dispatchers')->assertSee('Lorna Reyes')->assertSee('+639171230001');

        // Lorna signs in with her password and the texted code, and lands on Book a ride.
        $this->post('/logout');
        $this->app['auth']->forgetGuards();
        $this->post('/login', ['phone_number' => '+639171230001', 'password' => 'Terminal2026'])->assertRedirect('/login/verify');
        $this->post('/login/verify', ['code' => OtpService::MOCK_CODE])->assertRedirect('/toda/book');
        $this->assertAuthenticatedAs($lorna);
        $this->get('/dashboard')->assertRedirect('/toda/book');
        $this->get('/toda/book')->assertOk()->assertSee('Your bookings')->assertDontSee('Save codes')->assertDontSee('Driver vetting');
        foreach (['/toda/queue', '/toda/fares', '/toda/dispatchers', '/toda/rides', '/admin/users', '/dashboard/queue'] as $page) {
            $this->get($page)->assertForbidden();
        }
        $this->post('/toda/book/codes', ['codes' => []])->assertForbidden();

        // She books, sees only her own rides, and cannot cancel the president's.
        $this->driver(2);
        $this->post('/toda/book', $this->walkIn(['contact_name' => 'Booked by Lorna']))->assertSessionHas('status');
        $mine = Booking::where('contact_name', 'Booked by Lorna')->sole();
        $this->assertSame($lorna->id, $mine->booked_by);
        $this->getJson('/toda/book/feed')->assertOk()->assertJsonCount(1)->assertJsonPath('0.name', 'Booked by Lorna');
        $theirs = Booking::where('contact_name', 'Booked by president')->sole();
        $theirs->update(['status' => 'PENDING', 'trip_id' => null]);
        $this->post("/toda/book/{$theirs->id}/cancel")->assertForbidden();

        // Switched off: signed out at once.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->president)->post("/toda/dispatchers/{$lorna->id}/toggle")->assertSessionHas('status');
        $this->assertFalse($lorna->fresh()->is_active);
        $this->actingAs($lorna->fresh())->get('/toda/book')->assertForbidden();
        $this->assertGuest();
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'toda_dispatcher_disabled']);
    }

    public function test_a_phoned_in_booking_goes_to_the_nearest_terminal_and_can_be_cancelled(): void
    {
        $t = $this->terminal->location;
        $call = $this->walkIn(['channel' => 'HOTLINE', 'terminal_id' => '', 'pickup_latitude' => $t->latitude + 0.003, 'pickup_longitude' => $t->longitude, 'pickup_address' => 'Mercury Drug']);

        // No driver waiting: the dispatcher is told, nothing is booked.
        $this->actingAs($this->president)->from('/toda/book')->post('/toda/book', $call)->assertRedirect('/toda/book')->assertSessionHasErrors('channel');
        $this->assertSame(0, Booking::count());
        // Validation: the caller's pickup must be pinned, and a bad number is refused.
        $this->post('/toda/book', ['pickup_latitude' => null] + $call)->assertSessionHasErrors('pickup_latitude');
        $this->post('/toda/book', ['contact_phone' => '12345'] + $call)->assertSessionHasErrors('contact_phone');

        $this->driver();
        $this->post('/toda/book', $call)->assertSessionHasNoErrors();
        $booking = Booking::where('booking_channel', 'HOTLINE')->firstOrFail();
        $this->assertSame('Mercury Drug', $booking->pickup_address);
        $this->assertEqualsWithDelta($t->latitude + 0.003, $booking->pickup_location->latitude, 0.00001);

        $this->sms->shouldReceive('send')->once()->with('+639171234567', Mockery::pattern('/cancelled/'))->andReturnTrue();
        $this->post("/toda/book/{$booking->id}/cancel")->assertSessionHas('status', 'Booking cancelled.');
        $this->assertSame('CANCELLED', $booking->fresh()->status);
        $this->assertSame('WAITING', TerminalQueue::firstOrFail()->status); // the driver keeps their place

        // An app booking cannot be cancelled from this page.
        DB::table('bookings')->where('id', $booking->id)->update(['booking_channel' => 'APP', 'status' => 'PENDING']);
        $this->post("/toda/book/{$booking->id}/cancel")->assertNotFound();
    }

    public function test_book_by_text_refuses_the_secret_in_the_url(): void
    {
        // A secret in the query string ends up in server and proxy logs, so only the header counts.
        config(['services.sms_inbound.secret' => 's3cret']);

        $this->postJson('/api/v1/sms/inbound?secret=s3cret', ['from' => '09181112222', 'message' => 'SAKAY'])->assertForbidden();
        $this->postJson('/api/v1/sms/inbound?secret=s3cret', ['from' => '09181112222', 'message' => 'SAKAY'], ['X-Webhook-Secret' => 'nope'])->assertForbidden();
        $this->postJson('/api/v1/sms/inbound', ['from' => '09181112222', 'message' => 'SAKAY', 'secret' => 's3cret'])->assertForbidden();
    }

    public function test_book_by_text(): void
    {
        $text = fn (string $message, string $from = '09181112222') => $this->postJson('/api/v1/sms/inbound', ['from' => $from, 'message' => $message], ['X-Webhook-Secret' => 's3cret']);

        // Off until a secret is configured; a wrong secret is refused.
        $text('SAKAY BAY1')->assertNotFound();
        config(['services.sms_inbound.secret' => 's3cret']);
        $this->postJson('/api/v1/sms/inbound', ['from' => '09181112222', 'message' => 'SAKAY'], ['X-Webhook-Secret' => 'nope'])->assertForbidden();

        $text('hello')->assertOk()->assertJsonPath('reply', fn ($r) => str_contains($r, 'text SAKAY'));
        $text('SAKAY BAY1 City Hall')->assertJsonPath('reply', fn ($r) => str_contains($r, 'do not know that terminal code'));

        $this->actingAs($this->president)->post('/toda/book/codes', ['codes' => [$this->terminal->id => 'bay1']])->assertSessionHas('status');
        $this->assertSame('BAY1', $this->terminal->fresh()->sms_code);
        $this->post('/toda/book/codes', ['codes' => [$this->terminal->id => 'BAY 1']])->assertSessionHasErrors('codes.'.$this->terminal->id);

        // Phase 35.4: once the terminal is known, replies carry the town's hotline.
        $town = $this->terminal->toda->lgu_municipality;
        Town::updateOrCreate(['name' => $town], ['status' => 'ACTIVE', 'hotline_phone' => '0917 555 0100']);
        $hotline = " Questions? Call the {$town} hotline: 0917 555 0100.";
        $text('sakay bay1 city hall')->assertJsonPath('reply', fn ($r) => str_contains($r, 'No tricycle is waiting') && str_ends_with($r, $hotline));
        $text('hello', '09181113333')->assertJsonPath('reply', fn ($r) => ! str_contains($r, 'hotline'));

        // A town not open yet says so, instead of "no tricycle".
        Town::where('name', $town)->update(['status' => 'SETUP']);
        $this->driver();
        $text('SAKAY BAY1', '09181113333')->assertJsonPath('reply', "iPasada: iPasada is not open in {$town} yet. We will let you know when it starts.{$hotline}");
        Town::where('name', $town)->update(['status' => 'ACTIVE']);

        // A landmark name gives the real drop-off and fare.
        $t = $this->terminal->location;
        DestinationQrCode::create(['toda_id' => $this->terminal->toda_id, 'qr_type' => 'DESTINATION_LANDMARK', 'landmark_name' => 'San Pablo City Hall', 'destination_location' => new Point($t->latitude + 0.007, $t->longitude, 4326), 'qr_hash' => str_repeat('a', 64)]);
        $text('SAKAY BAY1 city hall')->assertJsonPath('reply', fn ($r) => str_contains($r, 'to San Pablo City Hall, fare ₱') && str_ends_with($r, $hotline));
        $booking = Booking::where('booking_channel', 'SMS')->firstOrFail();
        $this->assertSame('+639181112222', $booking->contact_phone);
        $this->assertSame('San Pablo City Hall', $booking->dropoff_address);
        $this->assertEqualsWithDelta($t->latitude + 0.007, $booking->dropoff_location->latitude, 0.00001);

        $text('SAKAY BAY1')->assertJsonPath('reply', fn ($r) => str_contains($r, 'already have a tricycle booking'));
        $text('CANCEL')->assertJsonPath('reply', 'iPasada: Your tricycle booking is cancelled.');
        $this->assertSame('CANCELLED', $booking->fresh()->status);

        // Too many texts from one number in an hour are ignored (no reply, so no SMS loop).
        $text('hi', '09190000000');
        foreach (range(2, AssistedBookingService::SMS_PER_HOUR) as $i) {
            $text('hi', '09190000000');
        }
        $text('hi', '09190000000')->assertOk()->assertJsonPath('reply', null);
    }

    /** Phase 39.4 and 39.5 */
    public function test_a_text_ride_to_an_unknown_place_gets_its_fare_at_dropoff_and_can_be_called(): void
    {
        config(['services.sms_inbound.secret' => 's3cret', 'services.calls.driver' => '']);
        $this->terminal->update(['sms_code' => 'BAY1']);
        $pedro = $this->driver();
        $this->postJson('/api/v1/sms/inbound', ['from' => '09181112222', 'message' => 'SAKAY BAY1 Brgy San Roque'], ['X-Webhook-Secret' => 's3cret'])
            ->assertJsonPath('reply', fn ($r) => str_contains($r, 'by distance, set when you get off'));
        $booking = Booking::where('booking_channel', 'SMS')->firstOrFail();
        $this->assertTrue($booking->fare_at_dropoff);
        $quoted = (float) $booking->calculated_fare;

        $this->sms->shouldReceive('send')->once()->with('+639181112222', Mockery::on(fn ($m) => str_contains($m, 'Fare by distance, from ₱')))->andReturnTrue();
        $offer = DispatchLog::where('booking_id', $booking->id)->firstOrFail();
        $this->actingAs($pedro, 'sanctum')->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk();
        $this->getJson('/api/v1/driver/trips/current')->assertJsonPath('trip.bookings.0.fare_at_dropoff', true)->assertJsonPath('trip.bookings.0.can_call', false);

        // 39.5: calls are off until a provider is set; then the driver can call the text rider.
        $this->postJson("/api/v1/bookings/{$booking->id}/call")->assertStatus(409)->assertJsonPath('reason', 'CALLS_OFF');
        config(['services.calls.driver' => 'log']);
        $this->getJson('/api/v1/driver/trips/current')->assertJsonPath('trip.bookings.0.can_call', true);
        $this->postJson("/api/v1/bookings/{$booking->id}/call")->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'Your number stays hidden'));
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'masked_call_placed']);
        $stranger = $this->driver(null);
        $this->actingAs($stranger, 'sanctum')->postJson("/api/v1/bookings/{$booking->id}/call")->assertNotFound();
        $this->actingAs($pedro, 'sanctum');

        // On board, then about 2.2 km along the GPS trail (more than the straight line).
        $booking->refresh()->update(['status' => 'BOARDED', 'boarded_at' => now()->subMinutes(10)]);
        $t = $this->terminal->location;
        foreach ([[0, 0], [0.01, 0], [0.01, 0.0104]] as $i => [$dLat, $dLng]) {
            TripLocationTrack::create(['trip_id' => $booking->trip_id, 'driver_id' => $pedro->id, 'location' => new Point($t->latitude + $dLat, $t->longitude + $dLng, 4326), 'recorded_at' => now()->subMinutes(9 - $i)]);
        }
        $limit = $this->getJson("/api/v1/driver/bookings/{$booking->id}/fare-limit")->assertOk()->json();
        $this->assertEqualsWithDelta(2.2, $limit['distance_km'], 0.15);
        $this->assertTrue($limit['from_gps']);
        $this->assertGreaterThan($quoted, $limit['max']);
        $this->assertSame($quoted, (float) $limit['minimum']);

        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff")->assertStatus(422)->assertJsonPath('reason', 'FARE_REQUIRED');
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff", ['fare' => $limit['max'] + 1])->assertStatus(422)->assertJsonPath('reason', 'FARE_TOO_HIGH');
        $this->assertSame('BOARDED', $booking->fresh()->status);

        $fare = $limit['max'] - 2;
        $this->sms->shouldReceive('send')->once()->with('+639181112222', Mockery::on(fn ($m) => str_contains($m, 'Your fare is ₱'.number_format($fare, 0))))->andReturnTrue();
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff", ['fare' => $fare])->assertOk()->assertJsonPath('fare', fn ($f) => (float) $f === (float) $fare);
        $booking->refresh();
        $this->assertSame('COMPLETED', $booking->status);
        $this->assertSame((float) $fare, (float) $booking->calculated_fare);
        $this->assertNotNull($booking->fare_set_at);
        $this->assertSame(0, $booking->payments()->where('status', 'PENDING')->where('amount', '!=', $fare)->count());
        $this->assertDatabaseHas('system_activity_logs', ['action' => 'dropoff_fare_set']);
        $this->getJson("/api/v1/driver/bookings/{$booking->id}/fare-limit")->assertStatus(409);
        // A finished ride cannot be called.
        $this->postJson("/api/v1/bookings/{$booking->id}/call")->assertStatus(409);
    }

    /** Phase 39.4: the town ordinance sets the cap; a thin GPS trail falls back to the last point. */
    public function test_the_dropoff_fare_cap_uses_the_ordinance_and_the_last_gps_point(): void
    {
        config(['services.sms_inbound.secret' => 's3cret']);
        $this->terminal->update(['sms_code' => 'BAY1']);
        $pedro = $this->driver();
        $town = (string) $this->terminal->toda->lgu_municipality;
        FareOrdinance::create(['lgu_municipality' => $town, 'ordinance_number' => 'ORD-39', 'trip_type' => 'IRIDE', 'base_fare' => 20, 'base_distance_meters' => 1000,
            'per_km_rate' => 4, 'night_differential_fee' => 3, 'max_peak_multiplier' => 1.00, 'effective_from' => today()->subDay()]);
        $this->postJson('/api/v1/sms/inbound', ['from' => '09181112222', 'message' => 'SAKAY BAY1 Brgy San Roque'], ['X-Webhook-Secret' => 's3cret'])->assertOk();
        $booking = Booking::where('booking_channel', 'SMS')->firstOrFail();
        $offer = DispatchLog::where('booking_id', $booking->id)->firstOrFail();
        $this->actingAs($pedro, 'sanctum')->postJson("/api/v1/driver/offers/{$offer->id}/accept")->assertOk();
        $booking->refresh()->update(['status' => 'BOARDED', 'boarded_at' => now()->subMinutes(10)]);

        // Tracking was mostly off: one point 3 km away, then one after the rider got off.
        $t = $booking->pickup_location;
        $far = new Point($t->latitude + 0.027, $t->longitude, 4326);
        TripLocationTrack::create(['trip_id' => $booking->trip_id, 'driver_id' => $pedro->id, 'location' => $far, 'recorded_at' => now()->subMinutes(4)]);
        TripLocationTrack::create(['trip_id' => $booking->trip_id, 'driver_id' => $pedro->id, 'location' => new Point($t->latitude + 0.09, $t->longitude, 4326), 'recorded_at' => now()->subMinute()]);

        $fares = app(FareCalculatorService::class);
        $meters = $fares->distanceMeters($t, $far);
        $night = $fares->isNight(now()->timezone(FareCalculatorService::TIMEZONE)) ? 3 : 0;
        $expected = (float) ceil(20 + ($meters - 1000) / 1000 * 4 + $night + DropoffFareService::MARGIN_PESOS);

        // Sent later from offline: the drop-off was 2 minutes ago, so the last point does not count.
        $at = now()->subMinutes(2)->toIso8601String();
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff", ['happened_at' => $at])->assertStatus(422)
            ->assertJsonPath('reason', 'FARE_REQUIRED')->assertJsonPath('from_gps', false)
            ->assertJsonPath('max', fn ($m) => (float) $m === $expected);
        $this->postJson("/api/v1/driver/bookings/{$booking->id}/dropoff", ['happened_at' => $at, 'fare' => $expected])->assertOk();
        $this->assertSame($expected, (float) $booking->fresh()->calculated_fare);
    }

    public function test_text_codes_are_unique_and_contacts_are_cleared_after_the_retention_period(): void
    {
        $other = Terminal::create(['toda_id' => $this->terminal->toda_id, 'name' => 'Church Terminal', 'location' => $this->terminal->location, 'is_active' => true, 'sms_code' => 'CHURCH']);
        $this->actingAs($this->president)->post('/toda/book/codes', ['codes' => [$this->terminal->id => 'church']])->assertSessionHasErrors('codes');
        $this->assertNull($this->terminal->fresh()->sms_code);
        $this->assertSame('CHURCH', $other->fresh()->sms_code);

        $this->driver();
        $this->post('/toda/book', $this->walkIn());
        $booking = Booking::firstOrFail();
        $this->travel(31)->days();
        $removed = app(DataRetentionService::class)->run();
        $this->assertSame(1, $removed['RETENTION_BOOKING_CONTACT_DAYS']);
        $booking->refresh();
        $this->assertNull($booking->contact_name);
        $this->assertNull($booking->contact_phone);
        $this->assertSame('WALK_IN', $booking->booking_channel);
    }
}
