<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\KycVerification;
use App\Models\PassengerProfile;
use App\Models\PassengerSavedPlace;
use App\Models\RatingFeedback;
use App\Models\SosIncident;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserConsent;
use App\Models\UserEmergencyContact;
use App\Models\UserTrustedDevice;
use App\Support\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The passenger's own account, from the app's Account tab: details, consents, and the
 * RA 10173 (Data Privacy Act) rights to a copy of their data and to erasure.
 */
class PassengerAccountController extends Controller
{
    /**
     * PATCH /me/profile: name, birthday, sex, email and home address.
     * Once identity is verified (Tier 2), the name and birthday match the checked ID and are locked.
     * The mobile number is the sign-in and changes only through a texted code, so it is not here.
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...PersonName::rules(),
            'birth_date' => ['required', 'date_format:Y-m-d', 'before:today', 'after:1900-01-01'],
            'sex' => ['required', Rule::in(['MALE', 'FEMALE'])],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'address_street' => ['nullable', 'string', 'max:150'],
            'address_barangay' => ['required', 'string', 'max:100'],
            'address_city' => ['required', 'string', 'max:100'],
        ], PersonName::MESSAGES + [
            'birth_date.before' => 'Your birthday must be in the past.',
            'birth_date.date_format' => 'Enter your birthday as YYYY-MM-DD, for example 1995-08-21.',
        ]);

        $user = $request->user();
        $name = PersonName::attributes($data);
        $profile = $user->passengerProfile ?? PassengerProfile::create(['user_id' => $user->id]);

        if ($profile->kyc_tier === 'TIER_2_VERIFIED') {
            $changed = $name['first_name'] !== $user->first_name
                || $name['middle_name'] !== $user->middle_name
                || $name['last_name'] !== $user->last_name
                || $data['birth_date'] !== $user->birth_date?->format('Y-m-d');
            if ($changed) {
                throw ValidationException::withMessages([
                    'first_name' => 'Your name and birthday match your verified ID and can’t be changed in the app. Contact iPasada support if they are wrong.',
                ]);
            }
        }

        $user->update([
            ...$name,
            'birth_date' => $data['birth_date'],
            'sex' => $data['sex'],
            'email' => filled($data['email'] ?? null) ? Str::lower(trim($data['email'])) : null,
        ]);
        $profile->update([
            'address_street' => PersonName::clean($data['address_street'] ?? null),
            'address_barangay' => PersonName::clean($data['address_barangay']),
            'address_city' => PersonName::clean($data['address_city']),
        ]);

        $user->refresh();

        return response()->json([
            'message' => 'Your details are saved.',
            ...AuthController::userPayload($user),
            ...AuthController::passengerDetails($user),
        ]);
    }

    /** Languages the apps can show. */
    public const LOCALES = ['en', 'fil'];

    /** The passenger's app preferences, as /auth/me and PATCH /me/preferences return them. */
    public static function preferences(User $user): array
    {
        return [
            'locale' => in_array($user->locale, self::LOCALES, true) ? $user->locale : 'en',
            // Ride updates (driver found, arriving, trip done) are always sent.
            'notify_ride_updates' => true,
            'notify_promos' => (bool) $user->notify_promos,
            // Picked first on the fare screen; can still be changed per ride.
            'default_payment_method' => $user->default_payment_method ?? 'CASH',
        ];
    }

    /** PATCH /me/preferences {locale?, notify_promos?, default_payment_method?} */
    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'locale' => ['sometimes', Rule::in(self::LOCALES)],
            'notify_promos' => ['sometimes', 'boolean'],
            'default_payment_method' => ['sometimes', Rule::in(['CASH', 'GCASH', 'MAYA'])],
        ]);
        $user = $request->user();
        $user->update($data);

        return response()->json(self::preferences($user->refresh()));
    }

    /** GET /me/consents: what the passenger agreed to, which version, and when (no IP or device). */
    public function consents(Request $request): JsonResponse
    {
        return response()->json(
            UserConsent::where('user_id', $request->user()->id)->latest('consented_at')
                ->get(['consent_type', 'policy_version', 'consented_at'])
                ->map(fn (UserConsent $c) => [
                    'consent_type' => $c->consent_type,
                    'policy_version' => $c->policy_version,
                    'consented_at' => $c->consented_at?->toIso8601String(),
                ]),
        );
    }

    /**
     * GET /me/data-export: a copy of the passenger's personal data as JSON (RA 10173 right of
     * access). ID photos and selfies are not included; the export says how to ask for them.
     */
    public function export(Request $request): JsonResponse
    {
        $user = $request->user();
        $bookings = Booking::where('passenger_id', $user->id)->with(['trip.driver:id,full_name', 'trip.vehicle:id,plate_number'])->latest()->get();
        $ratings = RatingFeedback::where('passenger_id', $user->id)->get(['booking_id', 'rating', 'feedback_text', 'created_at']);

        return response()->json([
            'exported_at' => now()->toIso8601String(),
            'account' => [
                ...AuthController::userPayload($user),
                ...AuthController::passengerDetails($user),
                'created_at' => $user->created_at?->toIso8601String(),
            ],
            'emergency_contacts' => UserEmergencyContact::where('user_id', $user->id)->oldest()->get(['contact_name', 'relationship', 'contact_phone', 'created_at']),
            'saved_places' => PassengerSavedPlace::where('user_id', $user->id)->get()->map->toApi(),
            'consents' => UserConsent::where('user_id', $user->id)->oldest('consented_at')->get(['consent_type', 'policy_version', 'consented_at', 'ip_address']),
            'identity_checks' => KycVerification::where('user_id', $user->id)->oldest()->get(['status', 'id_type', 'created_at']),
            'rides' => $bookings->map(fn (Booking $b) => PassengerBookingController::historyRow($b, $ratings->firstWhere('booking_id', $b->id)?->rating))->values(),
            'ratings_given' => $ratings->map(fn ($r) => ['booking_id' => $r->booking_id, 'rating' => $r->rating, 'feedback' => $r->feedback_text, 'created_at' => $r->created_at?->toIso8601String()])->values(),
            'support_requests' => SupportTicket::where('user_id', $user->id)->oldest()->get()->map->toApi()->values(),
            'sos_alerts' => SosIncident::where('reported_by_user_id', $user->id)->oldest()->get(['trip_id', 'status', 'created_at', 'resolved_at']),
            'not_included' => 'ID photos, selfies and GPS tracks are not in this file. Ask iPasada support for them.',
        ]);
    }

    /**
     * DELETE /me {password}: erases the passenger's account (RA 10173 right to erasure).
     *
     * Signs out every device; removes saved places, trusted phones and emergency contacts;
     * blanks the name, birthday, sex, email and address; frees the mobile number for a new
     * sign-up; then soft-deletes the account. Rides, ratings, payments, SOS alerts and ID checks
     * stay (linked to the blanked account) for safety reports and the law.
     */
    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string']]);
        $user = $request->user();

        if (! Hash::check($data['password'], (string) $user->password)) {
            throw ValidationException::withMessages(['password' => 'That password is wrong.']);
        }
        $profile = $user->passengerProfile;
        abort_if(
            Booking::where('passenger_id', $user->id)->whereIn('status', ['PENDING', 'ACCEPTED', 'BOARDED'])->exists(),
            409,
            'Finish or cancel your current ride before deleting your account.',
        );
        abort_if(
            $profile && ($profile->is_suspended || (float) $profile->unpaid_penalty_balance > 0),
            409,
            'Your account has an unpaid penalty or is suspended. Contact iPasada support to close it.',
        );

        DB::transaction(function () use ($user, $profile) {
            $user->tokens()->delete();
            PassengerSavedPlace::where('user_id', $user->id)->delete();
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

        return response()->json(['message' => 'Your iPasada account is deleted.']);
    }
}
