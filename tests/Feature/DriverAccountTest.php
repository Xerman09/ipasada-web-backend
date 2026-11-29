<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\CommissionRecord;
use App\Models\DriverProfile;
use App\Models\RatingFeedback;
use App\Models\SupportTicket;
use App\Models\Terminal;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** The rider app's Account tab: ratings, earnings and support for drivers. */
class DriverAccountTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Terminal $terminal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
    }

    private function user(UserRole $role, string $name): User
    {
        return User::create(['full_name' => $name, 'phone_number' => '+6391400000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role]);
    }

    private function driver(string $status = 'APPROVED'): User
    {
        $d = $this->user(UserRole::DRIVER, 'Ramon Dizon');
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'DL'.$this->n, 'verification_status' => $status]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => 'P-'.$this->n, 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);

        return $d;
    }

    private function ride(User $driver, float $fare, float $commission, ?int $stars = null, ?string $comment = null, int $daysAgo = 0): Booking
    {
        $at = now()->subDays($daysAgo);
        $trip = Trip::create(['toda_id' => $this->terminal->toda_id, 'terminal_id' => $this->terminal->id, 'driver_id' => $driver->id, 'vehicle_id' => $driver->vehicles()->value('id'),
            'trip_type' => 'IRIDE', 'status' => 'COMPLETED', 'started_at' => $at, 'completed_at' => $at]);
        $pax = $this->user(UserRole::PASSENGER, 'Ana Reyes');
        $t = $this->terminal->location;
        $b = Booking::create(['trip_id' => $trip->id, 'passenger_id' => $pax->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => new Point($t->latitude, $t->longitude, 4326), 'dropoff_location' => new Point($t->latitude + 0.01, $t->longitude, 4326),
            'calculated_fare' => $fare, 'boarding_pin' => '1111', 'share_token' => Str::random(64), 'dropped_off_at' => $at]);
        CommissionRecord::create(['trip_id' => $trip->id, 'driver_id' => $driver->id, 'gross_fare' => $fare, 'commission_rate' => 0.1, 'commission_amount' => $commission])
            ->forceFill(['created_at' => $at])->save();
        if ($stars) {
            RatingFeedback::create(['booking_id' => $b->id, 'passenger_id' => $pax->id, 'driver_id' => $driver->id, 'rating' => $stars, 'feedback_text' => $comment]);
        }

        return $b;
    }

    public function test_a_driver_sees_their_ratings_without_passenger_names(): void
    {
        $driver = $this->driver();
        $this->ride($driver, 20, 2, 5, 'Very careful driver.');
        $this->ride($driver, 20, 2, 4);
        $this->ride($driver, 20, 2, 2, 'Took a long way.');
        $this->ride($this->driver(), 20, 2, 1, 'Someone else’s ride.');

        $res = $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/ratings')->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('average', 3.67)
            ->assertJsonPath('breakdown.5', 1)
            ->assertJsonPath('breakdown.1', 0)
            ->assertJsonCount(3, 'recent');
        $this->assertStringNotContainsString('Ana Reyes', $res->getContent());
        $this->assertStringNotContainsString('Someone else', $res->getContent());
    }

    public function test_earnings_per_day_with_commission_and_what_was_kept(): void
    {
        $driver = $this->driver('SUSPENDED'); // suspended drivers still see their earnings
        $this->ride($driver, 20, 2);
        $this->ride($driver, 30, 3);
        $this->ride($driver, 15, 1.5, daysAgo: 2);
        $this->ride($driver, 99, 9.9, daysAgo: 10); // outside the 7 days

        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/driver/earnings')->assertOk()
            ->assertJsonPath('days', 7)
            ->assertJsonCount(7, 'by_day')
            ->assertJsonPath('by_day.0.passengers', 2)
            ->assertJsonPath('by_day.0.fares', 50)
            ->assertJsonPath('by_day.0.kept', 45)
            ->assertJsonPath('totals.fares', 65)
            ->assertJsonPath('totals.commission', 6.5);
        $this->getJson('/api/v1/driver/earnings?days=30')->assertJsonPath('totals.fares', 164)->assertJsonCount(30, 'by_day');
    }

    public function test_drivers_can_send_support_requests_about_their_own_trips(): void
    {
        $driver = $this->driver();
        $mine = $this->ride($driver, 20, 2);
        $other = $this->ride($this->driver(), 20, 2);
        $this->actingAs($driver, 'sanctum');

        $this->postJson('/api/v1/me/support-tickets', ['category' => 'LOST_ITEM', 'message' => 'A passenger left a phone in my tricycle.', 'booking_id' => $mine->id])->assertCreated();
        $this->postJson('/api/v1/me/support-tickets', ['category' => 'PAYMENT', 'message' => 'Not my trip, should fail.', 'booking_id' => $other->id])->assertStatus(422);
        $this->getJson('/api/v1/me/support-tickets')->assertOk()->assertJsonCount(1);
        $this->assertSame($driver->id, SupportTicket::firstOrFail()->user_id);
    }

    public function test_passengers_cannot_read_driver_insights(): void
    {
        $this->actingAs($this->user(UserRole::PASSENGER, 'Pia'), 'sanctum')->getJson('/api/v1/driver/ratings')->assertForbidden();
    }
}
