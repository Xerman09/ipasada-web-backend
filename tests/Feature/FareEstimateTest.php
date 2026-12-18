<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\PassengerProfile;
use App\Models\Terminal;
use App\Models\User;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Task 9.3: the fare sheet's estimate before booking. */
class FareEstimateTest extends TestCase
{
    use RefreshDatabase;

    private Terminal $terminal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->terminal = Terminal::firstOrFail();
    }

    private function passenger(string $tier = 'TIER_1_BASIC'): User
    {
        $p = User::create(['full_name' => 'Rider', 'phone_number' => '+639004100001', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $p->id, 'kyc_tier' => $tier]);

        return $p;
    }

    /** Pickup $north degrees north of the terminal, drop-off 0.02 degrees (about 2.2 km) further. */
    private function estimate(User $passenger, float $north = 0.0, array $overrides = [])
    {
        $t = $this->terminal->location;

        return $this->actingAs($passenger, 'sanctum')->postJson('/api/v1/passenger/fare-estimate', $overrides + [
            'pickup_latitude' => $t->latitude + $north, 'pickup_longitude' => $t->longitude,
            'dropoff_latitude' => $t->latitude + $north + 0.02, 'dropoff_longitude' => $t->longitude,
            'booker_latitude' => $t->latitude + $north, 'booker_longitude' => $t->longitude,
            'gps_accuracy_meters' => 8, 'is_mock_gps' => false,
        ]);
    }

    public function test_it_prices_both_rides_at_a_terminal_without_booking(): void
    {
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila')); // Tuesday afternoon, off-peak

        $res = $this->estimate($this->passenger('TIER_2_VERIFIED'))->assertOk()
            ->assertJsonPath('toda.name', $this->terminal->toda->name)
            ->assertJsonPath('terminal.at_terminal', true)
            ->assertJsonPath('options.IRIDE.available', true)
            ->assertJsonPath('options.WERIDE.trip_type', 'WERIDE')
            ->assertJsonPath('peak.active', false)
            ->assertJsonPath('payment.upgrade_required', false)
            // Phase 36.4: 2.2 km at the starting 14 km/h (no past rides yet).
            ->assertJsonPath('trip_minutes', 10);

        // 2.2 km: ₱15 for the first km plus ₱5 per km after (iRide), ₱12 + ₱3 per km (weRide).
        $this->assertEqualsWithDelta(21.12, $res->json('options.IRIDE.quote.total'), 0.2);
        $this->assertEqualsWithDelta(15.67, $res->json('options.WERIDE.quote.total'), 0.2);
        $this->assertSame(0, Booking::count());
    }

    public function test_away_from_a_terminal_weride_joins_a_passing_shared_ride(): void
    {
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila'));

        $this->estimate($this->passenger('TIER_2_VERIFIED'), 0.01)->assertOk()  // about 1.1 km away
            ->assertJsonPath('terminal.at_terminal', false)
            ->assertJsonPath('options.WERIDE.trip_type', 'WERIDE_SHARED');
    }

    public function test_rush_hour_shows_the_peak_multiplier(): void
    {
        $this->travelTo(Carbon::parse('2026-01-27 07:30:00', 'Asia/Manila')); // Tuesday morning rush

        $this->estimate($this->passenger('TIER_2_VERIFIED'))->assertOk()
            ->assertJsonPath('peak.active', true)
            ->assertJsonPath('peak.multiplier', 1.2);
    }

    public function test_a_new_cash_passenger_is_told_to_upgrade_before_booking(): void
    {
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila'));
        $passenger = $this->passenger();

        $this->estimate($passenger)->assertOk()
            ->assertJsonPath('payment.upgrade_required', true)
            ->assertJsonPath('payment.triggers.0.trigger', 'NEW_CASH_PASSENGER')
            ->assertJsonPath('payment.options.1.action', 'SWITCH_TO_DIGITAL_PREPAYMENT');

        // Paying ahead with GCash clears it.
        $this->estimate($passenger, 0.0, ['payment_method' => 'GCASH'])->assertOk()
            ->assertJsonPath('payment.upgrade_required', false);
    }

    public function test_mock_gps_and_unserved_areas_are_refused(): void
    {
        $passenger = $this->passenger();

        $this->estimate($passenger, 0.0, ['is_mock_gps' => true])->assertStatus(422)->assertJsonPath('reason', 'MOCK_GPS');
        $this->estimate($passenger, 1.0)->assertStatus(422)->assertJsonPath('reason', 'OUTSIDE_SERVICE_AREA'); // about 110 km away
    }

    public function test_only_passengers_can_ask(): void
    {
        $driver = User::create(['full_name' => 'Driver', 'phone_number' => '+639004100002', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);

        $this->estimate($driver)->assertForbidden();
    }
}
