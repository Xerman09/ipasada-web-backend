<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\ConductReview;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\SupportTicket;
use App\Models\SystemConfiguration;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\ComplaintService;
use App\Support\TodaHours;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/** Phase 26: an owner and a deadline for every request, reminders and takeover, the passenger's rating, and reviews from repeated complaints. */
class ComplaintDeadlinesTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    private User $driver;

    private User $president;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-04 09:00:00', 'Asia/Manila'));
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        // These tests follow the plain clock; TODA open hours have their own test below.
        $this->clockAroundTheClock();
        $this->terminal = Terminal::firstOrFail();
        $this->president = User::where('role', 'TODA_PRESIDENT')->firstOrFail();
        $this->driver = User::factory()->role(UserRole::DRIVER)->create(['full_name' => 'Jun Dela Cruz']);
        DriverProfile::create(['user_id' => $this->driver->id, 'license_number' => 'L1', 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $this->driver->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => '14', 'is_active' => true, 'approved_at' => now()]);
    }

    private function clockAroundTheClock(): void
    {
        SystemConfiguration::where('key', 'TODA_OPEN_HOUR')->update(['value' => '0']);
        SystemConfiguration::where('key', 'TODA_CLOSE_HOUR')->update(['value' => '24']);
        SystemConfiguration::where('key', 'SUPPORT_HOLIDAYS')->update(['value' => '']);
    }

    private function passenger(string $name = 'Ana Reyes'): User
    {
        return User::factory()->role(UserRole::PASSENGER)->create(['full_name' => $name]);
    }

    private function ride(User $passenger): Booking
    {
        $vehicle = Vehicle::firstOrCreate(['driver_id' => $this->driver->id], ['plate_number' => 'P-'.Str::random(5), 'mtop_number' => 'M1',
            'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C1', 'engine_number' => 'E1']);
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $this->driver->id, 'vehicle_id' => $vehicle->id,
            'trip_type' => 'IRIDE', 'status' => 'COMPLETED', 'started_at' => now(), 'completed_at' => now()]);
        $p = $this->terminal->location;

        return Booking::create(['trip_id' => $trip->id, 'passenger_id' => $passenger->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => new Point($p->latitude, $p->longitude, 4326), 'dropoff_location' => new Point($p->latitude + 0.01, $p->longitude, 4326),
            'dropoff_address' => 'Public market', 'calculated_fare' => 20, 'boarding_pin' => '1111', 'share_token' => Str::random(64)]);
    }

    private function complain(User $passenger, string $category = 'RIDE_ISSUE', ?Booking $ride = null): SupportTicket
    {
        $ride ??= $this->ride($passenger);
        $id = $this->actingAs($passenger, 'sanctum')->postJson('/api/v1/me/support-tickets', ['category' => $category, 'message' => 'The driver was rude and overcharged me.', 'booking_id' => $ride->id])
            ->assertCreated()->json('ticket.id');

        return SupportTicket::findOrFail($id);
    }

    public function test_a_ride_problem_goes_to_the_toda_with_a_deadline_and_the_passenger_follows_each_step_and_rates_it(): void
    {
        $ana = $this->passenger();
        $ride = $this->ride($ana);
        $res = $this->actingAs($ana, 'sanctum')->postJson('/api/v1/me/support-tickets', ['category' => 'RIDE_ISSUE', 'message' => 'The driver was rude to me.', 'booking_id' => $ride->id])
            ->assertCreated()
            ->assertJsonPath('ticket.owner', 'TODA')
            ->assertJsonPath('ticket.owner_label', 'Sample Poblacion TODA')
            ->assertJsonPath('ticket.is_late', false)
            ->assertJsonPath('ticket.steps.0.label', 'Request received')
            ->assertJsonPath('ticket.can_rate', false);
        $this->assertStringContainsString('Sample Poblacion TODA will reply here by Dec 6, 9:00 AM', $res->json('message'));
        $ticket = SupportTicket::findOrFail($res->json('ticket.id'));
        $this->assertSame($this->driver->id, $ticket->driver_id);
        $this->assertTrue($ticket->due_at->eq(now()->addHours(48)));

        // A safety concern stays with iPasada and gets 12 hours; an account question has no driver.
        $safety = $this->complain($this->passenger('Bea'), 'SAFETY');
        $this->assertSame('IPASADA', $safety->owner);
        $this->assertTrue($safety->due_at->eq(now()->addHours(12)));
        $this->actingAs($ana, 'sanctum')->postJson('/api/v1/me/support-tickets', ['category' => 'ACCOUNT', 'message' => 'How do I change my number?'])->assertCreated()
            ->assertJsonPath('ticket.owner', 'IPASADA');

        // The president answers it; another TODA's president can't see it.
        $this->actingAs($this->president)->get('/toda/complaints')->assertOk()->assertSee('The driver was rude to me.')->assertSee('Due in')->assertDontSee('overcharged');
        $this->get("/toda/complaints/{$ticket->id}")->assertOk()->assertSee('Jun Dela Cruz')->assertSee('Request received')->assertDontSee($ana->phone_number);
        $otherToda = Toda::create(['name' => 'Other TODA', 'code' => 'OTH-01', 'lgu_municipality' => 'Sample Municipality',
            'boundary_polygon' => new Polygon([new LineString([new Point(15, 121, 4326), new Point(15, 121.01, 4326), new Point(15.01, 121.01, 4326), new Point(15, 121, 4326)], 4326)], 4326)]);
        $this->actingAs(User::factory()->role(UserRole::TODA_PRESIDENT)->create(['toda_id' => $otherToda->id]))->get("/toda/complaints/{$ticket->id}")->assertForbidden();

        // Rating before it is resolved is refused.
        $this->actingAs($ana, 'sanctum')->postJson("/api/v1/me/support-tickets/{$ticket->id}/rating", ['rating' => 5])->assertStatus(422);

        $this->actingAs($this->president)->post("/toda/complaints/{$ticket->id}/reply", ['reply' => 'Kinausap na namin ang driver. Pasensya po.', 'status' => 'RESOLVED'])
            ->assertRedirect(route('toda.complaints.index'));
        $this->post("/toda/complaints/{$ticket->id}/reply", ['reply' => 'Again', 'status' => 'RESOLVED'])->assertStatus(422);

        $this->actingAs($this->passenger('Stranger'), 'sanctum')->postJson("/api/v1/me/support-tickets/{$ticket->id}/rating", ['rating' => 1])->assertNotFound();
        $list = $this->actingAs($ana, 'sanctum')->getJson('/api/v1/me/support-tickets')->assertOk();
        $mine = collect($list->json())->firstWhere('id', $ticket->id);
        $this->assertSame(['Request received', 'Sent to the team handling it', 'Reply sent', 'Resolved'], array_column($mine['steps'], 'label'));
        $this->assertTrue($mine['can_rate']);
        $this->postJson("/api/v1/me/support-tickets/{$ticket->id}/rating", ['rating' => 6])->assertJsonValidationErrors('rating');
        $this->postJson("/api/v1/me/support-tickets/{$ticket->id}/rating", ['rating' => 4, 'comment' => 'Mabilis sumagot.'])->assertOk()
            ->assertJsonPath('ticket.rating', 4)->assertJsonPath('ticket.can_rate', false);
        $this->postJson("/api/v1/me/support-tickets/{$ticket->id}/rating", ['rating' => 5])->assertStatus(422);

        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->actingAs($admin)->get("/admin/support/{$ticket->id}")->assertOk()->assertSee('rated how it was handled')->assertSee('Mabilis sumagot.');
        $this->get('/admin/support?status=RESOLVED')->assertOk()->assertSee('4★');
        $this->get('/admin/support')->assertOk()->assertSee('100%'); // resolved on time
    }

    public function test_the_toda_gets_a_reminder_then_ipasada_takes_over_when_it_is_late_and_a_late_ipasada_request_is_flagged(): void
    {
        $ticket = $this->complain($this->passenger());
        $service = app(ComplaintService::class);

        $this->travel(41)->hours();
        $this->assertSame(['reminded' => 0, 'escalated' => 0, 'late' => 0, 'late_again' => 0], $service->tick());
        $this->travel(2)->hours(); // 5 hours left
        $this->assertSame(1, $service->tick()['reminded']);
        $this->assertSame(0, $service->tick()['reminded'], 'one reminder only');
        $this->assertNotNull($ticket->fresh()->reminded_at);

        $this->travel(6)->hours(); // past 48 hours
        $this->assertSame(1, $service->tick()['escalated']);
        $ticket->refresh();
        $this->assertSame('IPASADA', $ticket->owner);
        $this->assertTrue($ticket->due_at->eq(now()->addHours(ComplaintService::TAKEOVER_HOURS)));
        $steps = collect($ticket->toApi()['steps'])->pluck('label');
        $this->assertContains('Late: iPasada support took over', $steps);
        $this->assertNotContains('Reminder: deadline near', $steps, 'reminders are staff-only');

        // The TODA can still read it but no longer answer it.
        $this->actingAs($this->president)->get("/toda/complaints/{$ticket->id}")->assertOk()->assertSee('iPasada support is handling this one now.');
        $this->post("/toda/complaints/{$ticket->id}/reply", ['reply' => 'Sorry po', 'status' => 'RESOLVED'])->assertForbidden();

        $this->travel(25)->hours();
        $this->assertSame(1, $service->tick()['late']);
        $this->assertSame(0, $service->tick()['late'], 'flagged once');
        $admin = User::factory()->role(UserRole::ADMIN)->create(['staff_role' => 'SUPPORT']);
        $this->actingAs($admin)->get('/admin/support?status=LATE')->assertOk()->assertSee('Late by')->assertSee('The driver was rude');
        $this->get("/admin/support/{$ticket->id}")->assertOk()->assertSee('Late: flagged to the support lead and on call');

        // Phase 37.4: still open 4 hours after the first flag, it is flagged a second time, once.
        $this->travel(3)->hours();
        $this->assertSame(0, $service->tick()['late_again']);
        $this->travel(1)->hours();
        $this->assertSame(1, $service->tick()['late_again']);
        $this->assertSame(0, $service->tick()['late_again'], 'second alert once');
        $this->assertNotNull($ticket->fresh()->second_alert_at);
        $this->get("/admin/support/{$ticket->id}")->assertOk()->assertSee('Still late: support lead and on call told again');
        $this->assertNotContains('Still late: support lead and on call told again', collect($ticket->fresh()->toApi()['steps'])->pluck('label'), 'staff-only');
    }

    public function test_toda_deadlines_count_only_open_hours_and_skip_holidays(): void
    {
        // Friday Dec 4, 9:00 AM. TODAs answer 7 AM to 8 PM; Saturday is a holiday.
        SystemConfiguration::where('key', 'TODA_OPEN_HOUR')->update(['value' => '7']);
        SystemConfiguration::where('key', 'TODA_CLOSE_HOUR')->update(['value' => '20']);
        SystemConfiguration::where('key', 'SUPPORT_HOLIDAYS')->update(['value' => '2026-12-05, not-a-date']);

        // 48 open hours: 11 on Friday, none Saturday, 13 Sunday, 13 Monday, 11 Tuesday.
        $ticket = $this->complain($this->passenger());
        $this->assertSame('TODA', $ticket->owner);
        $this->assertSame('2026-12-08 18:00', $ticket->due_at->timezone('Asia/Manila')->format('Y-m-d H:i'));
        // Safety stays with iPasada on the plain clock.
        $safety = $this->complain($this->passenger('Bea'), 'SAFETY');
        $this->assertTrue($safety->due_at->eq(now()->addHours(12)));

        // Handed back to the TODA late at night: the clock starts at 7 the next open morning
        // (Sunday, after the Saturday holiday): 13 + 13 + 13 hours, then 9 on Wednesday.
        $this->travelTo(Carbon::parse('2026-12-04 22:30:00', 'Asia/Manila'));
        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->actingAs($this->president)->post("/toda/complaints/{$ticket->id}/hand-over", ['note' => 'For iPasada.'])->assertRedirect();
        $this->actingAs($admin)->post("/admin/support/{$ticket->id}/hand-over", ['to' => 'TODA', 'note' => 'Back to you.'])->assertRedirect();
        $this->assertSame('2026-12-09 16:00', $ticket->fresh()->due_at->timezone('Asia/Manila')->format('Y-m-d H:i'));

        $hours = new TodaHours(7, 20, ['2026-12-25']);
        $this->assertFalse($hours->isOpen(Carbon::parse('2026-12-24 06:59', 'Asia/Manila')));
        $this->assertTrue($hours->isOpen(Carbon::parse('2026-12-24 07:00', 'Asia/Manila')));
        $this->assertFalse($hours->isOpen(Carbon::parse('2026-12-25 12:00', 'Asia/Manila')));
        $this->assertSame('2026-12-26 08:00', $hours->addOpenHours(Carbon::parse('2026-12-24 19:00', 'Asia/Manila'), 2)->timezone('Asia/Manila')->format('Y-m-d H:i'));
        $this->assertSame(['2027-01-01'], TodaHours::dates('2027-01-01, 2027-02-30, x'));
        $this->assertTrue((new TodaHours(0, 24, []))->alwaysOpen());

        // The holiday list in Configuration can be cleared, and bad dates are refused.
        $configs = SystemConfiguration::pluck('value', 'key')->all();
        $this->actingAs($admin)->put('/admin/config', ['values' => ['SUPPORT_HOLIDAYS' => 'Dec 25'] + $configs])->assertSessionHasErrors('values.SUPPORT_HOLIDAYS');
        $this->put('/admin/config', ['values' => ['SUPPORT_HOLIDAYS' => ''] + $configs])->assertSessionHasNoErrors();
        $this->assertSame('', SystemConfiguration::where('key', 'SUPPORT_HOLIDAYS')->value('value'));
    }

    public function test_requests_can_be_passed_between_the_toda_and_ipasada(): void
    {
        $ticket = $this->complain($this->passenger());
        $this->actingAs($this->president)->post("/toda/complaints/{$ticket->id}/hand-over", ['note' => ''])->assertSessionHasErrors('note');
        $this->post("/toda/complaints/{$ticket->id}/hand-over", ['note' => 'Passenger wants a refund.'])->assertRedirect();
        $ticket->refresh();
        $this->assertSame('IPASADA', $ticket->owner);
        $this->assertTrue($ticket->due_at->eq(now()->addHours(24)));

        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->actingAs($admin)->get("/admin/support/{$ticket->id}")->assertOk()->assertSee('Note: Passenger wants a refund.')->assertSee('Send to SPL-POB-01');
        $this->post("/admin/support/{$ticket->id}/hand-over", ['to' => 'TODA', 'note' => 'Driver issue, please talk to him.'])->assertRedirect();
        $this->assertSame('TODA', $ticket->fresh()->owner);
        $this->post("/admin/support/{$ticket->id}/hand-over", ['to' => 'TODA'])->assertStatus(422);
        // An admin can reply to a TODA's request directly.
        $this->post("/admin/support/{$ticket->id}/reply", ['reply' => 'We refunded your fare.', 'status' => 'RESOLVED'])->assertRedirect();
        $this->assertSame('RESOLVED', $ticket->fresh()->status);

        // A request with no ride can't go to a TODA.
        $account = SupportTicket::create(['user_id' => $this->passenger('Cora')->id, 'category' => 'ACCOUNT', 'message' => 'Change my number please']);
        app(ComplaintService::class)->open($account);
        $this->post("/admin/support/{$account->id}/hand-over", ['to' => 'TODA'])->assertStatus(422);
    }

    public function test_the_driver_is_told_about_a_review_and_can_give_their_side(): void
    {
        foreach (['A', 'B', 'C'] as $name) {
            $this->complain($this->passenger($name));
        }
        $review = ConductReview::sole();
        $this->assertNotNull($review->driver_notified_at);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->driver->id, 'type' => 'CONDUCT_REVIEW', 'title' => 'Your rides are being reviewed']);

        $this->actingAs($this->driver, 'sanctum')->getJson('/api/v1/driver/conduct')->assertOk()
            ->assertJsonPath('reviews_waiting', 1)
            ->assertJsonPath('reviews.0.reason', '3 complaints in 30 days.')
            ->assertJsonPath('reviews.0.can_respond', true)
            ->assertJsonPath('reviews.0.response', null)
            ->assertJsonMissing(['name' => 'A']);
        $this->postJson("/api/v1/driver/conduct/reviews/{$review->id}/response", ['response' => 'short'])->assertJsonValidationErrors('response');
        $this->postJson("/api/v1/driver/conduct/reviews/{$review->id}/response", ['response' => 'There was a road closure that week, so trips took longer.'])->assertOk()
            ->assertJsonPath('response', 'There was a road closure that week, so trips took longer.');
        $this->getJson('/api/v1/driver/conduct')->assertJsonPath('reviews_waiting', 0);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->president->id, 'title' => 'A driver gave their side']);

        // Another driver can't answer it.
        $other = User::factory()->role(UserRole::DRIVER)->create();
        DriverProfile::create(['user_id' => $other->id, 'license_number' => 'L2', 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $other->id, 'toda_id' => $this->terminal->toda_id, 'body_number' => '15', 'is_active' => true, 'approved_at' => now()]);
        $this->actingAs($other, 'sanctum')->postJson("/api/v1/driver/conduct/reviews/{$review->id}/response", ['response' => 'Not my review at all, really.'])->assertNotFound();

        // The TODA and admins read it before deciding.
        $profile = DriverProfile::where('user_id', $this->driver->id)->firstOrFail();
        $this->actingAs($this->president)->get('/toda/complaints')->assertOk()->assertSee('Driver gave their side');
        $this->get("/toda/drivers/{$profile->id}/conduct")->assertOk()->assertSee("The driver's side", false)->assertSee('road closure that week');

        // Once closed, the driver sees the outcome and can no longer change their side.
        $this->post("/toda/drivers/{$profile->id}/conduct/review", ['outcome' => 'Checked: the road was closed that week.'])->assertRedirect();
        $this->actingAs($this->driver, 'sanctum')->getJson('/api/v1/driver/conduct')
            ->assertJsonPath('reviews.0.status', 'CLOSED')->assertJsonPath('reviews.0.can_respond', false)
            ->assertJsonPath('reviews.0.outcome', 'No action: Checked: the road was closed that week.');
        $this->postJson("/api/v1/driver/conduct/reviews/{$review->id}/response", ['response' => 'One more thing to add here.'])->assertStatus(422);
    }

    public function test_repeated_complaints_about_a_driver_open_a_review_that_closes_with_a_warning_or_no_action(): void
    {
        $this->complain($this->passenger('A'));
        $this->complain($this->passenger('B'), 'PAYMENT');
        $this->assertSame(0, ConductReview::count());
        $this->complain($this->passenger('C'));
        $review = ConductReview::sole();
        $this->assertSame('3 complaints in 30 days.', $review->reason);
        $this->assertCount(3, $review->ticket_ids);
        // A fourth adds to the same review.
        $this->complain($this->passenger('D'), 'SAFETY');
        $this->assertSame(1, ConductReview::count());
        $this->assertCount(4, $review->fresh()->ticket_ids);

        $profile = DriverProfile::where('user_id', $this->driver->id)->firstOrFail();
        $this->actingAs($this->president)->get('/toda/complaints')->assertOk()->assertSee('Drivers to review')->assertSee('4 complaints in 30 days.');
        $this->get("/toda/drivers/{$profile->id}/conduct")->assertOk()->assertSee('Needs a review')->assertSee('Complaints about this driver');
        $this->post("/toda/drivers/{$profile->id}/conduct", ['action' => 'WARNING', 'category' => 'RUDENESS', 'reason' => 'Repeated complaints about rudeness to passengers.'])->assertRedirect();
        $review->refresh();
        $this->assertSame('CLOSED', $review->status);
        $this->assertSame('Warning given.', $review->outcome);

        // Old complaints fall out of the window; new ones open a fresh review, closed with no action.
        $this->travel(31)->days();
        foreach (['E', 'F', 'G'] as $name) {
            $this->complain($this->passenger($name));
        }
        $this->assertSame(1, ConductReview::where('status', 'OPEN')->count());
        $admin = User::factory()->role(UserRole::ADMIN)->create();
        $this->actingAs($admin)->get('/admin/support')->assertOk()->assertSee('Drivers to review');
        $this->post("/admin/drivers/{$profile->id}/conduct/review", ['outcome' => 'short'])->assertSessionHasErrors('outcome');
        $this->post("/admin/drivers/{$profile->id}/conduct/review", ['outcome' => 'Checked the trips: the complaints were about traffic.'])->assertRedirect();
        $this->assertSame(0, ConductReview::where('status', 'OPEN')->count());
        $this->post("/admin/drivers/{$profile->id}/conduct/review", ['outcome' => 'Checked the trips: the complaints were about traffic.'])->assertStatus(422);

        // A driver reporting their own ride is not a complaint about them.
        $this->actingAs($this->driver, 'sanctum')->postJson('/api/v1/me/support-tickets', ['category' => 'RIDE_ISSUE', 'message' => 'The passenger did not pay.', 'booking_id' => $this->ride($this->passenger('H'))->id])
            ->assertCreated()->assertJsonPath('ticket.owner', 'IPASADA');
        $this->assertNull(SupportTicket::where('user_id', $this->driver->id)->sole()->driver_id);
    }
}
