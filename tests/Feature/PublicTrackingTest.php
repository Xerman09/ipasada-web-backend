<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** VULN-010: shared trip links stop working after the ride, and are rate limited. */
class PublicTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function booking(string $status, array $extra = []): Booking
    {
        $passenger = User::create(['full_name' => 'Ana Reyes', 'phone_number' => '+6390090'.random_int(10000, 99999), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);

        return Booking::create(array_merge([
            'passenger_id' => $passenger->id, 'trip_type' => 'IRIDE',
            'pickup_location' => new Point(14.5995, 120.9842, 4326), 'pickup_address' => '12 Mabini St',
            'dropoff_location' => new Point(14.6095, 120.9942, 4326), 'dropoff_address' => '34 Rizal Ave',
            'boarding_pin' => '1234', 'share_token' => Str::random(64), 'status' => $status,
        ], $extra));
    }

    public function test_a_live_trip_and_a_just_finished_trip_can_be_followed(): void
    {
        $live = $this->booking('ACCEPTED');
        $this->getJson("/track/{$live->share_token}/status")->assertOk()->assertJsonPath('pickup.address', '12 Mabini St');
        $this->get("/track/{$live->share_token}")->assertOk();

        $justDone = $this->booking('COMPLETED', ['dropped_off_at' => now()->subMinutes(10)]);
        $this->getJson("/track/{$justDone->share_token}/status")->assertOk()->assertJsonPath('status', 'COMPLETED');
    }

    public function test_the_link_stops_showing_addresses_after_the_grace_period(): void
    {
        $done = $this->booking('COMPLETED', ['dropped_off_at' => now()->subMinutes(31)]);
        $this->getJson("/track/{$done->share_token}/status")->assertStatus(410)->assertDontSee('Mabini');
        $this->get("/track/{$done->share_token}")->assertStatus(410)->assertSee('This trip has ended')->assertDontSee('Mabini');

        // Cancelled or no-show bookings have no drop-off time: they end when last updated.
        $cancelled = $this->booking('CANCELLED');
        Booking::whereKey($cancelled->id)->update(['updated_at' => now()->subHour()]);
        $this->getJson("/track/{$cancelled->share_token}/status")->assertStatus(410);

        $noShow = $this->booking('NO_SHOW');
        Booking::whereKey($noShow->id)->update(['updated_at' => now()->subMinutes(5)]);
        $this->getJson("/track/{$noShow->share_token}/status")->assertOk();
    }

    public function test_tracking_links_are_rate_limited(): void
    {
        $live = $this->booking('BOARDED');
        for ($i = 0; $i < 60; $i++) {
            $this->getJson("/track/{$live->share_token}/status")->assertOk();
        }
        $this->getJson("/track/{$live->share_token}/status")->assertStatus(429);
        $this->getJson('/track/'.str_repeat('a', 64).'/status')->assertStatus(429);
    }
}
