<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\DriverPayoutLine;
use App\Models\DriverProfile;
use App\Models\DriverTodaMembership;
use App\Models\DriverWallet;
use App\Models\IncentiveAward;
use App\Models\MoneyAdjustment;
use App\Models\PassengerSavedPlace;
use App\Models\TerminalQueue;
use App\Models\Trip;
use App\Models\User;
use App\Models\UserEmergencyContact;
use App\Models\UserTrustedDevice;
use App\Models\Vehicle;
use App\Models\WalletLink;
use App\Services\Payments\WalletLinkService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Erases a passenger or driver account (RA 10173 right to erasure), from the app or from a data
 * request in the portal. Drivers could do it in the app from Phase 41 (both app stores require it).
 *
 * Signs out every device; removes saved places, trusted phones and emergency contacts; blanks
 * the name, birthday, sex, email and address; frees the mobile number for a new sign-up; then
 * soft-deletes the account. Rides, ratings, payments, SOS alerts and ID checks stay (linked to
 * the blanked account) for safety reports and the law. Past audit-log entries are not edited
 * (a decision of 2026-12-01); they leave with the audit-log retention period.
 *
 * Drivers (decisions of 2026-12-19): only once their wallet is at exactly ₱0 and nothing is owed
 * either way, and never on a trip, in a terminal queue or holding a scheduled ride. Their TODA
 * membership ends (freeing the body number) and their vehicle and vehicle-care notes are removed.
 * License, papers, selfies, trips, earnings and commissions stay for safety reports and the law.
 */
class AccountErasureService
{
    /** Why this account cannot be erased right now, or null when it can. */
    public function blocker(User $user): ?string
    {
        if ($user->hasRole('DRIVER')) {
            return $this->driverBlocker($user);
        }
        if (! $user->hasRole('PASSENGER')) {
            return 'Only passenger and driver accounts can be erased this way. Portal accounts are closed by an admin.';
        }
        if (Booking::where('passenger_id', $user->id)->whereIn('status', ['PENDING', 'ACCEPTED', 'BOARDED'])->exists()) {
            return 'Finish or cancel your current ride before deleting your account.';
        }
        $profile = $user->passengerProfile;
        if ($profile && ($profile->is_suspended || (float) $profile->unpaid_penalty_balance > 0)) {
            return 'Your account has an unpaid penalty or is suspended. Contact iPasada support to close it.';
        }

        return null;
    }

    /**
     * The portal's data-request page erases passengers only. Drivers delete their own account in
     * the rider app (Phase 41), where the money and shift checks are explained to them.
     */
    public function portalBlocker(User $user): ?string
    {
        return $user->hasRole('PASSENGER') ? null : 'Only a linked passenger account can be erased here.';
    }

    private function driverBlocker(User $user): ?string
    {
        if (Trip::where('driver_id', $user->id)->whereIn('status', ['ASSIGNED', 'DRIVER_ARRIVED', 'IN_PROGRESS'])->exists()) {
            return 'Finish your current trip before deleting your account.';
        }
        if (TerminalQueue::where('driver_id', $user->id)->whereIn('status', ['WAITING', 'OFFERED', 'ON_TRIP'])->exists()) {
            return 'Leave the terminal queue and go off shift before deleting your account.';
        }
        if (DB::table('scheduled_rides')->where('driver_id', $user->id)->where('status', 'SCHEDULED')->exists()) {
            return 'Release your scheduled rides before deleting your account.';
        }
        if (DriverProfile::where('user_id', $user->id)->where('verification_status', 'SUSPENDED')->exists()) {
            return 'Your driver account is on hold. Contact your TODA or iPasada support to close it.';
        }
        $wallet = DriverWallet::where('driver_id', $user->id)->first();
        if ($wallet && (bccomp((string) $wallet->balance, '0', 2) !== 0 || $wallet->is_locked)) {
            return 'Your wallet must be at ₱0 first. Settle it with your TODA or iPasada support, then try again.';
        }
        if (DriverPayoutLine::where('driver_id', $user->id)->whereIn('status', ['PAID', 'DISPUTED'])->exists()) {
            return 'Confirm your last payout first, or wait until iPasada has checked it.';
        }
        if (IncentiveAward::where('driver_id', $user->id)->whereNull('paid_at')->exists()
            || MoneyAdjustment::where('driver_id', $user->id)->where('status', 'PENDING')->exists()) {
            return 'You have a bonus or adjustment still being paid. Wait for it, or contact iPasada support.';
        }

        return null;
    }

    public function erase(User $user): void
    {
        if ($blocker = $this->blocker($user)) {
            throw new \DomainException($blocker);
        }
        $isDriver = $user->hasRole('DRIVER');
        $profile = $user->passengerProfile;

        // Phase 33.7: end linked GCash / Maya accounts at the gateway first (best effort).
        foreach (WalletLink::where('user_id', $user->id)->whereIn('status', ['PENDING', 'ACTIVE'])->get() as $link) {
            rescue(fn () => app(WalletLinkService::class)->unlink($link), fn () => $link->update(['status' => 'ENDED']));
        }

        DB::transaction(function () use ($user, $profile, $isDriver) {
            $user->tokens()->delete();
            app(PitakaService::class)->forfeit($user);   // Phase 45: not cashed out; the app warns first
            if ($isDriver) {
                $this->eraseDriverParts($user);
            }
            PassengerSavedPlace::where('user_id', $user->id)->delete();
            DB::table('user_notifications')->where('user_id', $user->id)->delete();
            DB::table('trip_messages')->where('sender_id', $user->id)->delete();
            DB::table('scheduled_rides')->where('passenger_id', $user->id)->where('status', 'SCHEDULED')->update(['status' => 'CANCELLED', 'status_note' => 'Account deleted.', 'updated_at' => now()]);
            DB::table('recurring_rides')->where('passenger_id', $user->id)->delete();
            // Ad counts stay for advertiser reports, without the person.
            DB::table('ad_events')->where('user_id', $user->id)->update(['user_id' => null]);
            UserTrustedDevice::where('user_id', $user->id)->delete();
            UserEmergencyContact::where('user_id', $user->id)->get()->each(function (UserEmergencyContact $c) {
                $c->forceFill(['contact_name' => 'Deleted contact', 'relationship' => null, 'contact_phone' => 'DELETED'])->save();
                $c->delete();
            });
            $profile?->forceFill(['address_street' => null, 'address_barangay' => null, 'address_city' => null])->save();
            $profile?->delete();

            // Quietly: the audit log would otherwise copy the old name, number and email into a new row.
            // The delete() below still logs that the account was deleted, without personal data.
            $user->forceFill([
                'full_name' => $isDriver ? 'Deleted driver' : 'Deleted passenger',
                'first_name' => null,
                'middle_name' => null,
                'last_name' => null,
                'birth_date' => null,
                'sex' => null,
                'email' => null,
                // Unique, so a placeholder frees the real number for a new sign-up.
                'phone_number' => 'DEL'.substr(str_replace('-', '', (string) Str::uuid()), 0, 17),
                'password' => Hash::make(Str::random(64)),
                'device_fingerprint' => null,
                'fcm_token' => null,
                'is_active' => false,
            ])->saveQuietly();
            $user->delete();
        });
    }

    /** The driver-only part of erase(), inside its transaction. */
    private function eraseDriverParts(User $user): void
    {
        // Ending the membership frees the body number for another driver in the TODA.
        DriverTodaMembership::where('driver_id', $user->id)->get()->each(function (DriverTodaMembership $m) {
            $m->forceFill(['is_active' => false])->save();
            $m->delete();
        });
        Vehicle::where('driver_id', $user->id)->get()->each(fn (Vehicle $v) => $v->delete());
        DB::table('vehicle_care_items')->where('driver_id', $user->id)->delete();
        DB::table('fuel_logs')->where('driver_id', $user->id)->delete();
        TerminalQueue::where('driver_id', $user->id)->get()->each(fn (TerminalQueue $q) => $q->delete());
        // The profile (license number) and documents stay for the law; the profile is closed.
        DriverProfile::where('user_id', $user->id)->get()->each(fn (DriverProfile $d) => $d->delete());
    }
}
