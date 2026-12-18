<?php

namespace App\Services;

use App\Models\FraudFlag;
use App\Models\SystemActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Looks for fraud signals and keeps one flag per signal. Runs every 15 minutes.
 *  - SHARED_DEVICE: one phone used by 3 or more accounts, or by both a driver and a passenger.
 *  - FREQUENT_PAIR: one driver and one passenger finished 5 or more rides together in 7 days
 *    (fake trips to farm discounts or ratings).
 *  - FAKE_GPS: a driver's app was caught with mock GPS or impossible jumps 3 or more times in 7 days.
 *  - HIGH_RISK_BOOKINGS: a passenger made 3 or more bookings with a risk score of 60+ in 7 days.
 * A dismissed or acted-on flag reopens only when the count grows past the count at review.
 */
class FraudScanService
{
    public const WINDOW_DAYS = 7;

    public const DEVICE_ACCOUNTS = 3;

    public const PAIR_RIDES = 5;

    public const GPS_EVENTS = 3;

    public const RISKY_BOOKINGS = 3;

    public const RISK_SCORE = BookingOriginTrackerService::UPGRADE_RISK_SCORE;

    /** Phase 38.6: sign-ups with one referral code in WINDOW_DAYS that raise a flag. */
    public const REFERRAL_SIGNUPS = 5;

    public const GPS_ACTIONS = ['location_mock_gps_blocked', 'queue_join_mock_gps_blocked', 'location_impossible_jump_blocked'];

    public function __construct(private ActivityLoggerService $logger) {}

    /** @return int flags opened or reopened */
    public function scan(): int
    {
        $raised = 0;
        foreach ([...$this->sharedDevices(), ...$this->frequentPairs(), ...$this->fakeGps(), ...$this->riskyBookings(), ...$this->referralBursts()] as $finding) {
            $raised += $this->record($finding) ? 1 : 0;
        }

        return $raised;
    }

    public function dismiss(FraudFlag $flag, User $admin, string $note): void
    {
        $this->review($flag, $admin, 'DISMISSED', $note);
    }

    public function markActioned(FraudFlag $flag, User $admin, string $note): void
    {
        $this->review($flag, $admin, 'ACTIONED', $note);
    }

    private function review(FraudFlag $flag, User $admin, string $status, string $note): void
    {
        if ($flag->status !== 'OPEN') {
            throw new \DomainException('This flag was already reviewed.');
        }
        $flag->update(['status' => $status, 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'review_note' => $note, 'reviewed_count' => $flag->count]);
        $this->logger->log($status === 'DISMISSED' ? 'fraud_flag_dismissed' : 'fraud_flag_actioned', $flag, null, ['note' => $note]);
    }

    /** @param array{type: string, key: string, user_id: ?string, related_user_id: ?string, count: int, evidence: array} $f */
    private function record(array $f): bool
    {
        $flag = FraudFlag::where('signal_key', $f['key'])->first();
        $values = ['count' => $f['count'], 'evidence' => $f['evidence'], 'last_seen_at' => now(), 'user_id' => $f['user_id'], 'related_user_id' => $f['related_user_id']];

        if (! $flag) {
            FraudFlag::create([...$values, 'type' => $f['type'], 'signal_key' => $f['key'], 'status' => 'OPEN']);

            return true;
        }
        if ($flag->status !== 'OPEN' && $f['count'] > (int) $flag->reviewed_count) {
            $flag->update([...$values, 'status' => 'OPEN']);   // review note kept so the next admin sees it

            return true;
        }
        $flag->update($values);

        return false;
    }

    private function sharedDevices(): array
    {
        $rows = DB::query()->fromSub(
            DB::table('user_trusted_devices')->select('user_id', 'device_fingerprint')
                ->union(DB::table('users')->whereNotNull('device_fingerprint')->select('id as user_id', 'device_fingerprint')),
            'd')
            ->join('users', 'users.id', '=', 'd.user_id')->where('users.is_delete', false)
            ->select('d.device_fingerprint', 'users.id', 'users.role')->distinct()->get()
            ->groupBy('device_fingerprint');

        $out = [];
        foreach ($rows as $fingerprint => $accounts) {
            $roles = $accounts->pluck('role')->unique();
            $mixed = $roles->contains('DRIVER') && $roles->contains('PASSENGER');
            if ($accounts->count() < self::DEVICE_ACCOUNTS && ! $mixed) {
                continue;
            }
            $driver = $accounts->firstWhere('role', 'DRIVER');
            $out[] = [
                'type' => 'SHARED_DEVICE', 'key' => 'device:'.substr(hash('sha256', $fingerprint), 0, 40),
                'user_id' => $driver->id ?? $accounts->first()->id, 'related_user_id' => null, 'count' => $accounts->count(),
                'evidence' => ['accounts' => $accounts->map(fn ($a) => ['id' => $a->id, 'role' => $a->role])->values()->all(), 'driver_and_passenger' => $mixed],
            ];
        }

        return $out;
    }

    private function frequentPairs(): array
    {
        return DB::table('bookings')->join('trips', 'trips.id', '=', 'bookings.trip_id')
            ->where('bookings.status', 'COMPLETED')->where('bookings.is_delete', false)
            ->where('bookings.created_at', '>=', now()->subDays(self::WINDOW_DAYS))
            ->groupBy('trips.driver_id', 'bookings.passenger_id')
            ->havingRaw('COUNT(*) >= ?', [self::PAIR_RIDES])
            ->selectRaw('trips.driver_id, bookings.passenger_id, COUNT(*) AS rides, SUM(bookings.calculated_fare) AS fares, SUM(bookings.discount_amount_applied) AS discounts, MAX(bookings.id) AS last_booking')
            ->get()
            ->map(fn ($r) => [
                'type' => 'FREQUENT_PAIR', 'key' => "pair:{$r->driver_id}:{$r->passenger_id}",
                'user_id' => $r->driver_id, 'related_user_id' => $r->passenger_id, 'count' => (int) $r->rides,
                'evidence' => ['rides' => (int) $r->rides, 'fares' => round((float) $r->fares, 2), 'discounts' => round((float) $r->discounts, 2), 'last_booking_id' => $r->last_booking, 'days' => self::WINDOW_DAYS],
            ])->all();
    }

    private function fakeGps(): array
    {
        return SystemActivityLog::query()->whereIn('action', self::GPS_ACTIONS)->whereNotNull('user_id')
            ->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS))
            ->groupBy('user_id')->havingRaw('COUNT(*) >= ?', [self::GPS_EVENTS])
            ->selectRaw("user_id, COUNT(*) AS total, SUM(action <> 'location_impossible_jump_blocked') AS mock, SUM(action = 'location_impossible_jump_blocked') AS jumps, MAX(created_at) AS last_at")
            ->get()
            ->map(fn ($r) => [
                'type' => 'FAKE_GPS', 'key' => "gps:{$r->user_id}", 'user_id' => $r->user_id, 'related_user_id' => null, 'count' => (int) $r->total,
                'evidence' => ['mock_gps' => (int) $r->mock, 'impossible_jumps' => (int) $r->jumps, 'last_at' => (string) $r->last_at, 'days' => self::WINDOW_DAYS],
            ])->all();
    }

    /**
     * Phase 38.6: many friends signing up with one code in a short time, often fake accounts made
     * to collect referral vouchers. Evidence: how many, how many were rewarded, and how many
     * signed in on the referrer's own phone.
     */
    private function referralBursts(): array
    {
        return DB::table('referrals as r')->join('users as friend', 'friend.id', '=', 'r.referred_id')->join('users as ref', 'ref.id', '=', 'r.referrer_id')
            ->where('r.created_at', '>=', now()->subDays(self::WINDOW_DAYS))
            ->groupBy('r.referrer_id')->havingRaw('COUNT(*) >= ?', [self::REFERRAL_SIGNUPS])
            ->selectRaw("r.referrer_id, COUNT(*) AS total, SUM(r.status = 'REWARDED') AS rewarded,
                SUM(friend.device_fingerprint IS NOT NULL AND friend.device_fingerprint = ref.device_fingerprint) AS same_phone,
                TIMESTAMPDIFF(HOUR, MIN(r.created_at), MAX(r.created_at)) AS hours")
            ->get()
            ->map(fn ($r) => [
                'type' => 'REFERRAL_BURST', 'key' => "referral:{$r->referrer_id}", 'user_id' => $r->referrer_id, 'related_user_id' => null, 'count' => (int) $r->total,
                'evidence' => ['signups' => (int) $r->total, 'rewarded' => (int) $r->rewarded, 'same_phone' => (int) $r->same_phone, 'hours' => (int) $r->hours, 'days' => self::WINDOW_DAYS],
            ])->all();
    }

    private function riskyBookings(): array
    {
        return DB::table('bookings')->where('is_delete', false)
            ->where('origin_risk_score', '>=', self::RISK_SCORE)
            ->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS))
            ->groupBy('passenger_id')->havingRaw('COUNT(*) >= ?', [self::RISKY_BOOKINGS])
            ->selectRaw("passenger_id, COUNT(*) AS total, ROUND(AVG(origin_risk_score)) AS avg_score, SUM(status = 'NO_SHOW') AS no_shows, SUM(status = 'CANCELLED') AS cancelled")
            ->get()
            ->map(fn ($r) => [
                'type' => 'HIGH_RISK_BOOKINGS', 'key' => "risk:{$r->passenger_id}", 'user_id' => $r->passenger_id, 'related_user_id' => null, 'count' => (int) $r->total,
                'evidence' => ['bookings' => (int) $r->total, 'average_score' => (int) $r->avg_score, 'no_shows' => (int) $r->no_shows, 'cancelled' => (int) $r->cancelled, 'days' => self::WINDOW_DAYS],
            ])->all();
    }
}
