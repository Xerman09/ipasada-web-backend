<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Toda;
use App\Models\User;
use App\Services\TravelTimeService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Phase 36.4: arrival times from the town's past rides, by hour of day. */
class TravelTimeTest extends TestCase
{
    use RefreshDatabase;

    private const TOWN = 'Sample Municipality';

    private Toda $toda;

    private User $passenger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-18 15:00:00', 'Asia/Manila'));
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->toda = Toda::where('lgu_municipality', self::TOWN)->firstOrFail();
        $this->passenger = User::create(['full_name' => 'Ana Reyes', 'phone_number' => '+639008800001', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        app(TravelTimeService::class)->forget(self::TOWN);
    }

    /** A finished ride going $km north, boarded at $at and taking $minutes. */
    private function ride(Carbon $at, float $km, float $minutes): void
    {
        $from = new Point(14.0, 121.0, 4326);
        Booking::create(['passenger_id' => $this->passenger->id, 'toda_id' => $this->toda->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => $from, 'dropoff_location' => new Point(14.0 + $km / 111.195, 121.0, 4326),
            'boarding_pin' => '0000', 'share_token' => Str::random(40),
            'boarded_at' => $at, 'dropped_off_at' => $at->copy()->addSeconds((int) round($minutes * 60))]);
    }

    public function test_speeds_are_learned_per_hour_from_finished_rides(): void
    {
        $times = app(TravelTimeService::class);
        $this->assertSame(TravelTimeService::DEFAULT_KMH, $times->speedKmh(self::TOWN, 8), 'no rides yet');

        for ($i = 0; $i < 8; $i++) {
            $this->ride(Carbon::parse("2026-12-1{$i} 08:10"), 2, 12);   // morning rush: 10 km/h
            $this->ride(Carbon::parse("2026-12-1{$i} 14:20"), 2, 6);    // afternoon: 20 km/h
        }
        // Left out: too short, impossibly fast, and too old.
        $this->ride(Carbon::parse('2026-12-17 08:30'), 0.1, 1);
        $this->ride(Carbon::parse('2026-12-17 08:40'), 5, 2);
        $this->ride(Carbon::parse('2026-09-01 08:40'), 2, 60);
        $times->forget(self::TOWN);

        $this->assertEqualsWithDelta(10, $times->speedKmh(self::TOWN, 8), 0.05);
        $this->assertEqualsWithDelta(20, $times->speedKmh(self::TOWN, 14), 0.05);
        $this->assertEqualsWithDelta(15, $times->speedKmh(self::TOWN, 22), 0.05, 'an hour without enough rides uses the all-day speed');
        $this->assertSame(TravelTimeService::DEFAULT_KMH, $times->speedKmh('Another Town', 8));

        // 2 km at 08:00 takes 12 minutes; at 14:00, 6.
        $a = new Point(14.0, 121.0, 4326);
        $b = new Point(14.0 + 2 / 111.195, 121.0, 4326);
        $this->assertSame(12, $times->minutes($a, $b, self::TOWN, Carbon::parse('2026-12-18 08:05')));
        $this->assertSame(6, $times->minutes($a, $b, self::TOWN, Carbon::parse('2026-12-18 14:05')));
        $this->assertSame(1, $times->minutes($a, $a, self::TOWN), 'never zero');
    }
}
