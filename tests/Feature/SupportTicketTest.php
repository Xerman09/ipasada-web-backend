<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Mockery;
use Tests\TestCase;

/** Help center → Contact support / Report a problem, answered in the portal's Support inbox. */
class SupportTicketTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function passenger(): User
    {
        return User::create(['full_name' => 'Ana Reyes', 'phone_number' => '+6390070000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
    }

    private function booking(User $p): Booking
    {
        return Booking::create([
            'passenger_id' => $p->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => new Point(14.07, 121.32, 4326), 'dropoff_location' => new Point(14.08, 121.33, 4326),
            'dropoff_address' => 'Market', 'calculated_fare' => 20, 'boarding_pin' => '1234', 'share_token' => Str::random(32),
        ]);
    }

    public function test_a_passenger_can_send_and_list_requests_about_their_own_rides(): void
    {
        $ana = $this->passenger();
        $ride = $this->booking($ana);
        $other = $this->booking($this->passenger());
        $this->actingAs($ana, 'sanctum');

        $this->postJson('/api/v1/me/support-tickets', ['category' => 'LOST_ITEM', 'message' => '  I left my umbrella in the tricycle.  ', 'booking_id' => $ride->id])
            ->assertCreated()->assertJsonPath('ticket.status', 'OPEN')->assertJsonPath('ticket.message', 'I left my umbrella in the tricycle.');
        $this->postJson('/api/v1/me/support-tickets', ['category' => 'LOST_ITEM', 'message' => 'Not my ride at all.', 'booking_id' => $other->id])->assertStatus(422);
        $this->postJson('/api/v1/me/support-tickets', ['category' => 'COMPLAINT', 'message' => 'Hello there support'])->assertJsonValidationErrors('category');
        $this->postJson('/api/v1/me/support-tickets', ['category' => 'OTHER', 'message' => 'short'])->assertJsonValidationErrors('message');

        $this->getJson('/api/v1/me/support-tickets')->assertOk()->assertJsonCount(1)->assertJsonPath('0.booking_id', $ride->id);
    }

    public function test_open_requests_are_capped(): void
    {
        $ana = $this->passenger();
        $this->actingAs($ana, 'sanctum');
        foreach (range(1, SupportTicket::MAX_OPEN) as $i) {
            $this->postJson('/api/v1/me/support-tickets', ['category' => 'OTHER', 'message' => "Question number {$i} here"])->assertCreated();
        }
        $this->postJson('/api/v1/me/support-tickets', ['category' => 'OTHER', 'message' => 'One more question'])->assertStatus(422);
    }

    public function test_staff_reply_in_the_portal_and_the_passenger_sees_it(): void
    {
        $push = Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('send')->once()->andReturn(true);
        $this->app->instance(PushNotificationService::class, $push);

        $ana = $this->passenger();
        $ticket = SupportTicket::create(['user_id' => $ana->id, 'category' => 'SAFETY', 'message' => 'The driver was speeding.']);
        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

        $this->actingAs($admin)->get('/admin/support')->assertOk()->assertSee('Safety concern')->assertSee('Ana Reyes');
        $this->get("/admin/support/{$ticket->id}")->assertOk()->assertSee('The driver was speeding.');
        $this->post("/admin/support/{$ticket->id}/reply", ['reply' => 'Salamat. We spoke to the driver and his TODA.', 'status' => 'RESOLVED'])
            ->assertRedirect('/admin/support');

        $this->actingAs($ana, 'sanctum')->getJson('/api/v1/me/support-tickets')
            ->assertJsonPath('0.status', 'RESOLVED')
            ->assertJsonPath('0.reply', 'Salamat. We spoke to the driver and his TODA.');
    }

    public function test_passengers_cannot_open_the_inbox(): void
    {
        $this->actingAs($this->passenger())->get('/admin/support')->assertForbidden();
    }

    public function test_default_payment_method_is_a_preference(): void
    {
        $this->actingAs($this->passenger(), 'sanctum');
        $this->getJson('/api/v1/auth/me')->assertJsonPath('preferences.default_payment_method', 'CASH');
        $this->patchJson('/api/v1/me/preferences', ['default_payment_method' => 'GCASH'])->assertOk()->assertJsonPath('default_payment_method', 'GCASH');
        $this->patchJson('/api/v1/me/preferences', ['default_payment_method' => 'WALLET_CREDIT'])->assertJsonValidationErrors('default_payment_method');
    }
}
