<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\PassengerProfile;
use App\Models\SupportTicket;
use App\Models\SystemActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Portal → People → Passengers. */
class PassengerManagementTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
    }

    private function passenger(string $name, array $profile = []): User
    {
        $user = User::create(['full_name' => $name, 'phone_number' => '+6391700000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $user->id, ...$profile]);

        return $user;
    }

    public function test_admins_can_search_and_filter_passengers(): void
    {
        $ana = $this->passenger('Ana Reyes');
        $ben = $this->passenger('Ben Cruz', ['is_suspended' => true, 'no_show_strike_count' => 3, 'unpaid_penalty_balance' => 75]);
        User::factory()->role(UserRole::DRIVER)->create(['full_name' => 'Dan Driver']);
        $this->actingAs($this->admin);

        $this->get('/admin/passengers')->assertOk()->assertSee('Ana Reyes')->assertSee('Ben Cruz')->assertDontSee('Dan Driver');
        $this->get('/admin/passengers?q=ana')->assertOk()->assertSee('Ana Reyes')->assertDontSee('Ben Cruz');
        // A number typed the local way finds the +63 number.
        $this->get('/admin/passengers?q=0'.substr($ben->phone_number, 3))->assertSee('Ben Cruz')->assertDontSee('Ana Reyes');
        $this->get('/admin/passengers?filter=SUSPENDED')->assertSee('Ben Cruz')->assertDontSee('Ana Reyes');
        $this->get('/admin/passengers?filter=PENALTY')->assertSee('₱75.00 due', false);
    }

    public function test_the_passenger_page_shows_rides_and_support_and_is_audited(): void
    {
        $ana = $this->passenger('Ana Reyes');
        Booking::create([
            'passenger_id' => $ana->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => new Point(14.07, 121.32, 4326), 'dropoff_location' => new Point(14.08, 121.33, 4326),
            'dropoff_address' => 'Tanauan Public Market', 'calculated_fare' => 25, 'boarding_pin' => '1234', 'share_token' => Str::random(32),
        ]);
        SupportTicket::create(['user_id' => $ana->id, 'category' => 'LOST_ITEM', 'message' => 'Left my umbrella.', 'status' => 'OPEN']);

        $this->actingAs($this->admin)->get("/admin/passengers/{$ana->id}")->assertOk()
            ->assertSee('Tanauan Public Market')->assertSee('₱25.00', false)->assertSee('Lost item')->assertSee('Suspend booking');
        $this->assertTrue(SystemActivityLog::where('action', 'passenger_viewed')->exists());

        $driver = User::factory()->role(UserRole::DRIVER)->create();
        $this->get("/admin/passengers/{$driver->id}")->assertNotFound();
    }

    public function test_suspend_lift_and_settle_penalty_need_a_reason_and_are_logged(): void
    {
        $ben = $this->passenger('Ben Cruz', ['is_suspended' => true, 'no_show_strike_count' => 3, 'unpaid_penalty_balance' => 75]);
        $this->actingAs($this->admin);

        $this->post("/admin/passengers/{$ben->id}/unsuspend", ['reason' => 'short'])->assertSessionHasErrors('reason');
        $this->post("/admin/passengers/{$ben->id}/settle-penalty", ['how' => 'PAID', 'reason' => 'Paid cash at the TODA office, OR 1234.'])->assertRedirect();
        $this->post("/admin/passengers/{$ben->id}/unsuspend", ['reason' => 'Penalty paid at the TODA office.'])->assertRedirect();

        $profile = $ben->passengerProfile->fresh();
        $this->assertFalse($profile->is_suspended);
        $this->assertSame(0, $profile->no_show_strike_count);
        $this->assertSame('0.00', $profile->unpaid_penalty_balance);
        $this->assertTrue(SystemActivityLog::where('action', 'passenger_penalty_settled')->exists());
        $this->assertTrue(SystemActivityLog::where('action', 'passenger_unsuspended')->exists());

        $this->post("/admin/passengers/{$ben->id}/suspend", ['reason' => 'Harassed a driver, see support request.'])->assertRedirect();
        $this->assertTrue($profile->fresh()->is_suspended);
        $this->post("/admin/passengers/{$ben->id}/suspend", ['reason' => 'Harassed a driver, see support request.'])->assertStatus(422);
    }

    public function test_toda_presidents_and_guests_cannot_open_it(): void
    {
        $this->get('/admin/passengers')->assertRedirect('/login');
        $president = User::factory()->role(UserRole::TODA_PRESIDENT)->create();
        $this->actingAs($president)->get('/admin/passengers')->assertForbidden();
    }
}
