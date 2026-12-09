<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\PassengerProfile;
use App\Models\Terminal;
use App\Models\TerminalQueue;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 31.4: the requests the peak-hour load test makes (loadtest/peak-hour.js), each held to a
 * query budget. A change that adds queries per request (an N+1) fails here long before it shows
 * up as a slow load test. Raise a budget only on purpose.
 */
class LoadPathQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    private const BUDGET = ['announcements' => 3, 'ads' => 4, 'estimate' => 25, 'book' => 45, 'poll' => 8];

    public function test_the_load_test_requests_stay_within_their_query_budget(): void
    {
        $this->travelTo(Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila'));
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        config(['broadcasting.default' => 'null']);
        $terminal = Terminal::firstOrFail();
        for ($i = 1; $i <= 5; $i++) {
            $driver = User::create(['full_name' => "Driver {$i}", 'phone_number' => '+63900420000'.$i, 'password' => 'unused-password', 'role' => UserRole::DRIVER]);
            DriverProfile::create(['user_id' => $driver->id, 'license_number' => "LP{$i}", 'verification_status' => 'APPROVED']);
            DriverTodaMembership::create(['driver_id' => $driver->id, 'toda_id' => $terminal->toda_id, 'body_number' => "LP-{$i}", 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
            Vehicle::create(['driver_id' => $driver->id, 'plate_number' => "80{$i}-LPB", 'mtop_number' => "ML{$i}", 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => "CL{$i}", 'engine_number' => "EL{$i}"]);
            TerminalQueue::create(['terminal_id' => $terminal->id, 'driver_id' => $driver->id, 'queue_position' => $i, 'status' => 'WAITING', 'joined_at' => now(), 'last_heartbeat_at' => now()]);
        }
        $passenger = User::create(['full_name' => 'Rider', 'phone_number' => '+639004200099', 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $passenger->id, 'kyc_tier' => 'TIER_2_VERIFIED']);

        // The same body the load test sends.
        $t = $terminal->location;
        $trip = ['pickup_latitude' => $t->latitude + 0.002, 'pickup_longitude' => $t->longitude, 'dropoff_latitude' => $t->latitude + 0.015, 'dropoff_longitude' => $t->longitude,
            'booker_latitude' => $t->latitude + 0.002, 'booker_longitude' => $t->longitude, 'gps_accuracy_meters' => 8, 'is_mock_gps' => false, 'payment_method' => 'CASH'];
        $this->actingAs($passenger, 'sanctum');

        $queries = function (string $step, callable $request, int $status) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = $request();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();
            $response->assertStatus($status);
            $this->assertLessThanOrEqual(self::BUDGET[$step], $count, "{$step} made {$count} queries; its budget is ".self::BUDGET[$step].'.');

            return $response;
        };

        $queries('announcements', fn () => $this->getJson('/api/v1/announcements'), 200);
        $queries('ads', fn () => $this->getJson('/api/v1/ads?placement=RIDE_HOME&lat='.round($t->latitude, 3).'&lng='.round($t->longitude, 3)), 200);
        $queries('estimate', fn () => $this->postJson('/api/v1/passenger/fare-estimate', $trip), 200);

        $key = (string) Str::uuid();
        try {
            $book = $queries('book', fn () => $this->withHeader('Idempotency-Key', $key)->postJson('/api/v1/passenger/bookings', $trip + ['trip_type' => 'IRIDE']), 201);
        } finally {
            Redis::del('idempotency:booking:'.$passenger->id.':'.hash('sha256', $key));
        }
        $queries('poll', fn () => $this->getJson('/api/v1/passenger/bookings/'.$book->json('booking.id')), 200);
    }
}
