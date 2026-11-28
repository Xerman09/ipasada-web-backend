<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\PassengerSavedPlace;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** "Where to?" shortcuts: saved places and recent drop-offs. */
class PassengerPlacesTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function passenger(): User
    {
        return User::create(['full_name' => 'Pia', 'phone_number' => '+6390050000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
    }

    private function booking(User $p, float $lat, float $lng, ?string $name, string $status = 'COMPLETED', int $minutesAgo = 0): void
    {
        $b = Booking::create([
            'passenger_id' => $p->id, 'trip_type' => 'IRIDE', 'status' => $status,
            'pickup_location' => new Point(14.07, 121.32, 4326), 'dropoff_location' => new Point($lat, $lng, 4326),
            'dropoff_address' => $name, 'calculated_fare' => 20, 'boarding_pin' => '1234', 'share_token' => Str::random(32),
        ]);
        $b->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
    }

    public function test_home_and_work_are_one_each_and_others_are_capped(): void
    {
        $p = $this->passenger();
        $this->actingAs($p, 'sanctum');

        $this->postJson('/api/v1/passenger/places', ['label' => 'HOME', 'name' => 'Bahay', 'latitude' => 14.08, 'longitude' => 121.33])->assertCreated();
        $this->postJson('/api/v1/passenger/places', ['label' => 'HOME', 'name' => 'New  home', 'latitude' => 14.09, 'longitude' => 121.34])
            ->assertCreated()->assertJsonPath('name', 'New home');
        $this->assertSame(1, PassengerSavedPlace::where('user_id', $p->id)->where('label', 'HOME')->count());

        $this->postJson('/api/v1/passenger/places', ['label' => 'WORK', 'name' => 'Office', 'latitude' => 14.1, 'longitude' => 121.3])->assertCreated();
        foreach (range(1, PassengerSavedPlace::MAX_OTHER) as $i) {
            $this->postJson('/api/v1/passenger/places', ['label' => 'OTHER', 'name' => "Place {$i}", 'latitude' => 14 + $i / 100, 'longitude' => 121])->assertCreated();
        }
        $this->postJson('/api/v1/passenger/places', ['label' => 'OTHER', 'name' => 'One too many', 'latitude' => 14.5, 'longitude' => 121])->assertStatus(422);

        $this->postJson('/api/v1/passenger/places', ['label' => 'OTHER', 'name' => 'Tokyo', 'latitude' => 35.68, 'longitude' => 139.69])
            ->assertStatus(422)->assertJsonValidationErrors(['latitude', 'longitude']);
        $this->postJson('/api/v1/passenger/places', ['label' => 'SCHOOL', 'name' => 'X', 'latitude' => 14, 'longitude' => 121])->assertJsonValidationErrors('label');

        $saved = $this->getJson('/api/v1/passenger/places')->assertOk()->json('saved');
        $this->assertSame(['HOME', 'WORK', 'OTHER'], array_slice(array_column($saved, 'label'), 0, 3));
        $this->assertCount(2 + PassengerSavedPlace::MAX_OTHER, $saved);
    }

    public function test_recent_drop_offs_are_newest_first_without_repeats_or_saved_spots(): void
    {
        $p = $this->passenger();
        $this->booking($p, 14.1000, 121.3000, 'Market', minutesAgo: 30);
        $this->booking($p, 14.10001, 121.30001, 'Market again', minutesAgo: 10); // same spot, newer
        $this->booking($p, 14.2000, 121.4000, 'Church', minutesAgo: 20);
        $this->booking($p, 14.3000, 121.5000, 'Cancelled trip', 'CANCELLED', minutesAgo: 5);
        $this->booking($p, 14.4000, 121.6000, 'Home', minutesAgo: 1);
        $this->booking($this->passenger(), 14.5, 121.7, 'Someone else');
        PassengerSavedPlace::create(['user_id' => $p->id, 'label' => 'HOME', 'name' => 'Home', 'latitude' => 14.4, 'longitude' => 121.6]);

        $recent = $this->actingAs($p, 'sanctum')->getJson('/api/v1/passenger/places')->assertOk()->json('recent');

        $this->assertSame(['Market again', 'Church'], array_column($recent, 'name'));
    }

    public function test_places_are_private_and_passenger_only(): void
    {
        $p = $this->passenger();
        $place = PassengerSavedPlace::create(['user_id' => $p->id, 'label' => 'WORK', 'name' => 'Office', 'latitude' => 14.1, 'longitude' => 121.3]);

        $this->actingAs($this->passenger(), 'sanctum')->deleteJson("/api/v1/passenger/places/{$place->id}")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $driver = User::create(['full_name' => 'D', 'phone_number' => '+639005000099', 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
        $this->actingAs($driver, 'sanctum')->getJson('/api/v1/passenger/places')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($p, 'sanctum')->deleteJson("/api/v1/passenger/places/{$place->id}")->assertOk();
        $this->assertDatabaseMissing('passenger_saved_places', ['id' => $place->id]);
    }
}
