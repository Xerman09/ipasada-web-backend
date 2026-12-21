<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Exceptions\PaymentUpgradeRequiredException;
use App\Models\Booking;
use App\Models\PassengerProfile;
use App\Models\Terminal;
use App\Models\User;
use App\Services\BookingOriginTrackerService;
use Database\Seeders\SampleTodaAndFareSeeder;
use Database\Seeders\SystemConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

/** Task 5.4: riskier bookings need a Tier 2 passenger or GCash/Maya pre-payment. */
class PaymentUpgradeGateTest extends TestCase
{
    use RefreshDatabase;

    private Point $pickup;

    private BookingOriginTrackerService $tracker;

    private Carbon $day;

    private Carbon $night;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SystemConfigurationSeeder::class, SampleTodaAndFareSeeder::class]);
        $this->pickup = Terminal::firstOrFail()->location;
        $this->tracker = app(BookingOriginTrackerService::class);
        $this->day = Carbon::parse('2026-01-27 14:00:00', 'Asia/Manila');
        $this->night = Carbon::parse('2026-01-27 22:30:00', 'Asia/Manila');
    }

    private function passenger(string $tier = 'TIER_1_BASIC', int $completed = 5): User
    {
        static $n = 0;
        $user = User::create(['full_name' => 'Pax '.++$n, 'phone_number' => '+6390400000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'password' => 'unused-password', 'role' => UserRole::PASSENGER]);
        PassengerProfile::create(['user_id' => $user->id, 'kyc_tier' => $tier]);
        for ($i = 0; $i < $completed; $i++) {
            Booking::create(['passenger_id' => $user->id, 'trip_type' => 'IRIDE', 'pickup_location' => $this->pickup, 'dropoff_location' => $this->pickup,
                'boarding_pin' => '0000', 'share_token' => Str::random(40), 'status' => 'COMPLETED']);
        }

        return $user;
    }

    /** Assess a booking with the booker $offset metres from the pickup. */
    private function triggers(User $p, float $offset, Carbon $at, string $payment = 'CASH'): array
    {
        $booker = new Point($this->pickup->latitude + $offset / 111_195, $this->pickup->longitude, 4326);
        $assessment = $this->tracker->assess($p, $this->pickup, $booker, 10, false, $at);

        return array_column($this->tracker->upgradeTriggers($p, $assessment, $payment), 'trigger');
    }

    public function test_high_risk_score_blocks_cash_for_an_unverified_tier_1_passenger(): void
    {
        // New account (20) + night (20) + pickup 150 m away (20) = 60
        $p = $this->passenger(completed: 0);
        $booker = new Point($this->pickup->latitude + 150 / 111_195, $this->pickup->longitude, 4326);
        $assessment = $this->tracker->assess($p, $this->pickup, $booker, 10, false, $this->night);
        $this->assertSame(60, $assessment->riskScore);

        try {
            $this->tracker->enforcePaymentRequirement($p, $assessment, 'CASH');
            $this->fail('cash should be blocked');
        } catch (PaymentUpgradeRequiredException $e) {
            $body = $e->render()->getData(true);
            $this->assertSame(422, $e->render()->getStatusCode());
            $this->assertSame('PAYMENT_UPGRADE_REQUIRED', $body['reason']);
            $this->assertSame(60, $body['origin_risk_score']);
            $this->assertContains('HIGH_RISK_SCORE', array_column($body['triggers'], 'trigger'));
            $this->assertSame(['COMPLETE_TIER_2_KYC', 'SWITCH_TO_DIGITAL_PREPAYMENT'], array_column($body['options'], 'action'));
            $this->assertSame(['GCASH', 'MAYA'], $body['options'][1]['payment_methods']);
        }

        // Either way out works: pre-pay digitally, or become Tier 2.
        $this->tracker->enforcePaymentRequirement($p, $assessment, 'GCASH');
        $this->tracker->enforcePaymentRequirement($p, $assessment, 'MAYA');
        $p->passengerProfile->update(['kyc_tier' => 'TIER_2_VERIFIED']);
        $this->tracker->enforcePaymentRequirement($p->fresh(), $assessment, 'CASH');
        $this->addToAssertionCount(3);
    }

    public function test_each_trigger_on_its_own(): void
    {
        $regular = $this->passenger(completed: 5);

        $this->assertSame([], $this->triggers($regular, 20, $this->day), 'a regular daytime nearby cash ride is fine');
        $this->assertSame(['PICKUP_FAR_FROM_BOOKER'], $this->triggers($regular, 400, $this->day), 'over 300 m, even at score 50');
        $this->assertSame(['NIGHT_BOOKING'], $this->triggers($regular, 20, $this->night), 'night, even at score 20');
        $this->assertSame(['NEW_CASH_PASSENGER'], $this->triggers($this->passenger(completed: 1), 20, $this->day));
        $this->assertSame([], $this->triggers($this->passenger(completed: 2), 20, $this->day), '2 completed trips is enough for cash');
    }

    public function test_new_passenger_rule_applies_to_cash_only(): void
    {
        $new = $this->passenger(completed: 0);

        $this->assertSame(['NEW_CASH_PASSENGER'], $this->triggers($new, 20, $this->day, 'CASH'));
        $this->assertSame(['HIGH_RISK_SCORE', 'PICKUP_FAR_FROM_BOOKER', 'NEW_CASH_PASSENGER'], $this->triggers($new, 400, $this->day, 'CASH'));
        // Phase 45.5: a Pitaka fare is held when booking, so it is prepaid like GCash and Maya.
        $this->assertSame([], $this->triggers($new, 20, $this->day, 'PITAKA'));
        $this->assertSame([], $this->triggers($new, 400, $this->day, 'PITAKA'));
    }

    public function test_tier_2_passengers_and_digital_prepayment_are_never_blocked(): void
    {
        $worstCase = fn (User $p, string $pay) => $this->triggers($p, 600, $this->night, $pay);

        $this->assertSame([], $worstCase($this->passenger('TIER_2_VERIFIED', completed: 0), 'CASH'));
        $this->assertSame([], $worstCase($this->passenger(completed: 0), 'GCASH'));
        $this->assertSame([], $worstCase($this->passenger(completed: 0), 'MAYA'));
        $this->assertEqualsCanonicalizing(
            ['HIGH_RISK_SCORE', 'PICKUP_FAR_FROM_BOOKER', 'NIGHT_BOOKING', 'NEW_CASH_PASSENGER'],
            $worstCase($this->passenger(completed: 0), 'CASH'),
        );
    }

    public function test_unknown_payment_method_is_a_programming_error(): void
    {
        $p = $this->passenger();
        $assessment = $this->tracker->assess($p, $this->pickup, $this->pickup, 10, false, $this->day);

        $this->expectException(\InvalidArgumentException::class);
        $this->tracker->upgradeTriggers($p, $assessment, 'PAYPAL');
    }
}
