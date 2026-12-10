<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\PassengerSavedPlace;
use App\Models\User;
use App\Models\UserEmergencyContact;
use App\Models\UserTrustedDevice;
use App\Models\WalletLink;
use App\Services\Payments\WalletLinkService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Erases a passenger account (RA 10173 right to erasure), from the app or from a data request
 * in the portal.
 *
 * Signs out every device; removes saved places, trusted phones and emergency contacts; blanks
 * the name, birthday, sex, email and address; frees the mobile number for a new sign-up; then
 * soft-deletes the account. Rides, ratings, payments, SOS alerts and ID checks stay (linked to
 * the blanked account) for safety reports and the law. Past audit-log entries are not edited
 * (a decision of 2026-12-01); they leave with the audit-log retention period.
 */
class AccountErasureService
{
    /** Why this account cannot be erased right now, or null when it can. */
    public function blocker(User $user): ?string
    {
        if (! $user->hasRole('PASSENGER')) {
            return 'Only passenger accounts can be erased this way. Driver and portal accounts are closed by an admin.';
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

    public function erase(User $user): void
    {
        if ($blocker = $this->blocker($user)) {
            throw new \DomainException($blocker);
        }
        $profile = $user->passengerProfile;

        // Phase 33.7: end linked GCash / Maya accounts at the gateway first (best effort).
        foreach (WalletLink::where('user_id', $user->id)->whereIn('status', ['PENDING', 'ACTIVE'])->get() as $link) {
            rescue(fn () => app(WalletLinkService::class)->unlink($link), fn () => $link->update(['status' => 'ENDED']));
        }

        DB::transaction(function () use ($user, $profile) {
            $user->tokens()->delete();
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
                'full_name' => 'Deleted passenger',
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
}
