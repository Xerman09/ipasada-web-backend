<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\CommissionRecord;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\Terminal;
use App\Models\Toda;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WalletTransaction;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Tests\TestCase;

/** Portal → Earnings (admins: every TODA; presidents: their own). */
class EarningsReportTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
    }

    private function user(UserRole $role, string $name, ?string $todaId = null): User
    {
        return User::create(['full_name' => $name, 'phone_number' => '+6391500000'.str_pad((string) ++$this->n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => $role, 'toda_id' => $todaId]);
    }

    private function driver(Terminal $terminal): User
    {
        $d = $this->user(UserRole::DRIVER, 'Driver '.$this->n);
        DriverProfile::create(['user_id' => $d->id, 'license_number' => 'L'.$this->n, 'verification_status' => 'APPROVED']);
        DriverTodaMembership::create(['driver_id' => $d->id, 'toda_id' => $terminal->toda_id, 'body_number' => 'B-'.$this->n, 'is_active' => true, 'endorsed_at' => now(), 'approved_at' => now()]);
        Vehicle::create(['driver_id' => $d->id, 'plate_number' => 'P-'.$this->n, 'mtop_number' => 'M'.$this->n, 'mtop_expiration_date' => now()->addYear(), 'chassis_number' => 'C'.$this->n, 'engine_number' => 'E'.$this->n]);
        DriverWallet::create(['driver_id' => $d->id, 'balance' => 0]);

        return $d;
    }

    /** One completed ride with its commission, dropped off on the given day. */
    private function ride(User $driver, Terminal $terminal, float $fare, float $discount, float $commission, string $day): void
    {
        $at = $day.' 10:00:00';
        $trip = Trip::create(['toda_id' => $terminal->toda_id, 'terminal_id' => $terminal->id, 'driver_id' => $driver->id, 'vehicle_id' => $driver->vehicles()->value('id'),
            'trip_type' => 'IRIDE', 'status' => 'COMPLETED', 'started_at' => $at, 'completed_at' => $at]);
        $t = $terminal->location;
        Booking::create(['trip_id' => $trip->id, 'passenger_id' => $this->user(UserRole::PASSENGER, 'Pax')->id, 'trip_type' => 'IRIDE', 'status' => 'COMPLETED',
            'pickup_location' => new Point($t->latitude, $t->longitude, 4326), 'dropoff_location' => new Point($t->latitude + 0.01, $t->longitude, 4326),
            'calculated_fare' => $fare, 'discount_amount_applied' => $discount, 'boarding_pin' => '1111', 'share_token' => Str::random(64), 'dropped_off_at' => $at]);
        CommissionRecord::create(['trip_id' => $trip->id, 'driver_id' => $driver->id, 'gross_fare' => $fare, 'commission_rate' => 0.1, 'commission_amount' => $commission])
            ->forceFill(['created_at' => $at])->save();
    }

    private function topUp(User $driver, float $amount, string $source, string $day): void
    {
        WalletTransaction::create(['wallet_id' => $driver->wallet->id, 'amount' => $amount, 'type' => 'TOP_UP', 'source' => $source])
            ->forceFill(['created_at' => $day.' 09:00:00'])->save();
    }

    private function otherTerminal(): Terminal
    {
        $p = fn ($lat, $lng) => new Point($lat, $lng, 4326);
        $toda = Toda::create(['name' => 'Other TODA', 'code' => 'OTHER-01', 'lgu_municipality' => 'Elsewhere',
            'boundary_polygon' => new Polygon([new LineString([$p(14.1, 121.1), $p(14.1, 121.2), $p(14.2, 121.2), $p(14.1, 121.1)], 4326)], 4326)]);

        return Terminal::create(['toda_id' => $toda->id, 'name' => 'Other Terminal', 'location' => $p(14.15, 121.15), 'geofence_radius_meters' => 50]);
    }

    public function test_admins_see_totals_per_day_and_per_toda(): void
    {
        $home = Terminal::firstOrFail();
        $other = $this->otherTerminal();
        $a = $this->driver($home);
        $b = $this->driver($other);
        $this->ride($a, $home, 20, 0, 2, '2026-11-10');
        $this->ride($a, $home, 16, 4, 1.6, '2026-11-11');
        $this->ride($b, $other, 30, 0, 3, '2026-11-11');
        $this->ride($a, $home, 99, 0, 9.9, '2026-10-01'); // outside the range
        $this->topUp($a, 100, 'GCASH', '2026-11-10');
        $this->topUp($b, 50, 'TODA_CASH', '2026-11-11');

        $admin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
        $this->actingAs($admin)->get('/admin/earnings?from=2026-11-01&to=2026-11-30')->assertOk()
            ->assertSee('₱66.00', false)    // fares
            ->assertSee('₱4.00', false)     // discounts
            ->assertSee('₱6.60', false)     // commission
            ->assertSee('₱150.00', false)   // top-ups
            ->assertSee('GCash ₱100.00', false)
            ->assertSee('OTHER-01')->assertSee('Wed, Nov 11, 2026');

        $this->get('/admin/earnings?from=2026-11-01&to=2026-11-30&toda='.$other->toda_id)->assertSee('₱30.00', false)->assertDontSee('₱66.00', false);
    }

    public function test_presidents_only_see_their_toda_and_csv_downloads(): void
    {
        $home = Terminal::firstOrFail();
        $other = $this->otherTerminal();
        $this->ride($this->driver($home), $home, 20, 0, 2, '2026-11-10');
        $this->ride($this->driver($other), $other, 30, 0, 3, '2026-11-10');

        $president = $this->user(UserRole::TODA_PRESIDENT, 'Pres', $home->toda_id);
        $this->actingAs($president)->get('/toda/earnings?from=2026-11-01&to=2026-11-30&toda='.$other->toda_id)->assertOk()
            ->assertSee('₱20.00', false)->assertDontSee('₱30.00', false)->assertDontSee('OTHER-01');

        $csv = $this->get('/toda/earnings?from=2026-11-10&to=2026-11-11&format=csv');
        $csv->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $body = $csv->streamedContent();
        $this->assertStringContainsString('Date,"Completed rides"', $body);
        $this->assertStringContainsString('2026-11-10,1,20.00,0.00,2.00,18.00,0.00', $body);
        $this->assertStringContainsString('2026-11-11,0,0.00', $body);

        $this->get('/admin/earnings')->assertForbidden();
    }
}
