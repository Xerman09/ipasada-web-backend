<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\DriverProfile;
use App\Models\IdentityBlacklist;
use App\Models\PassengerProfile;
use App\Models\SystemConfiguration;
use App\Models\Toda;
use App\Models\User;
use App\Models\UserConsent;
use App\Models\UserEmergencyContact;
use App\Models\UserTrustedDevice;
use App\Services\ActivityLoggerService;
use App\Services\LegalContentService;
use App\Services\OtpService;
use App\Support\ApiTokens;
use App\Support\PasswordAttemptLimit;
use App\Support\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Mobile app authentication (Task 2.2): OTP, passenger/driver sign-up with the
 * device cap and identity blacklist, sign-in, FCM token, profile and sign-out.
 */
class AuthController extends Controller
{
    /** SIM Registration Act guard: at most this many live accounts per device. */
    public const MAX_ACCOUNTS_PER_DEVICE = 2;

    /** 1.1: sign-up also collects birthday, sex, email, home address and an emergency contact. */
    public const PRIVACY_POLICY_VERSION = '1.1';

    public const TERMS_OF_SERVICE_VERSION = '1.0';

    private const PHONE_RULE = ['required', 'string', 'regex:'.OtpService::PHONE_REGEX];

    private const PHONE_MESSAGE = ['phone_number.regex' => 'Use the +639XXXXXXXXX format, for example +639171234567.'];

    /** Name parts and a strong password typed twice, for both apps' sign-up. */
    private static function accountRules(): array
    {
        return [
            ...PersonName::rules(),
            'password' => ['required', 'string', 'max:255', 'confirmed', Password::min(8)->mixedCase()->numbers()->symbols()],
        ];
    }

    private const ACCOUNT_MESSAGES = PersonName::MESSAGES + ['password.confirmed' => 'The two passwords do not match.'];

    public function __construct(private readonly OtpService $otp) {}

    /** POST /auth/otp/send */
    public function sendOtp(Request $request): JsonResponse
    {
        $request->validate(['phone_number' => ['required', 'string', 'max:20']]);

        $result = $this->otp->sendOtp($request->string('phone_number'), $request->ip());

        return response()->json(['message' => 'We sent a 6-digit code to your phone.', ...$result]);
    }

    /** POST /auth/register-passenger */
    public function registerPassenger(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone_number' => self::PHONE_RULE,
            'otp' => ['required', 'digits:6'],
            ...self::accountRules(),
            'consent_given' => ['accepted'],
            'device_fingerprint' => ['required', 'string', 'max:255'],
            'birth_date' => ['required', 'date_format:Y-m-d', 'before:today', 'after:1900-01-01'],
            'sex' => ['required', Rule::in(['MALE', 'FEMALE'])],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'address_street' => ['nullable', 'string', 'max:150'],
            'address_barangay' => ['required', 'string', 'max:100'],
            'address_city' => ['required', 'string', 'max:100'],
            'emergency_contact_name' => ['required', 'string', 'max:100'],
            'emergency_contact_relationship' => ['required', 'string', 'max:50'],
            'emergency_contact_phone' => ['required', 'string', 'regex:'.OtpService::PHONE_REGEX, 'different:phone_number'],
        ], self::PHONE_MESSAGE + self::ACCOUNT_MESSAGES + [
            'birth_date.before' => 'Your birthday must be in the past.',
            'birth_date.date_format' => 'Enter your birthday as YYYY-MM-DD, for example 1995-08-21.',
            'emergency_contact_phone.regex' => 'Use the +639XXXXXXXXX format, for example +639171234567.',
            'emergency_contact_phone.different' => 'Add someone else\'s number, not your own.',
        ]);

        $this->assertCanRegister($data);

        $user = DB::transaction(function () use ($data, $request) {
            $user = $this->createUser($data, UserRole::PASSENGER);
            PassengerProfile::create([
                'user_id' => $user->id,
                'address_street' => PersonName::clean($data['address_street'] ?? null),
                'address_barangay' => PersonName::clean($data['address_barangay']),
                'address_city' => PersonName::clean($data['address_city']),
            ]);
            UserEmergencyContact::create([
                'user_id' => $user->id,
                'contact_name' => PersonName::clean($data['emergency_contact_name']),
                'relationship' => PersonName::clean($data['emergency_contact_relationship']),
                'contact_phone' => $data['emergency_contact_phone'],
            ]);
            $this->recordConsent($user, $request);

            return $user;
        });

        return $this->tokenResponse($user, $data['device_fingerprint'], 201);
    }

    /** POST /auth/register-driver */
    public function registerDriver(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone_number' => self::PHONE_RULE,
            'otp' => ['required', 'digits:6'],
            ...self::accountRules(),
            'consent_given' => ['accepted'],
            'device_fingerprint' => ['required', 'string', 'max:255'],
            'license_number' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9-]+$/'],
            'license_expiration_date' => ['required', 'date', 'after:today'],
        ], self::PHONE_MESSAGE + self::ACCOUNT_MESSAGES + ['license_expiration_date.after' => 'Your driver\'s license has expired. Renew it before signing up.']);

        $licenseNumber = strtoupper($data['license_number']);

        // Before the license checks, so only someone with a valid code learns a license's status (VULN-007).
        $this->assertCanRegister($data);

        if (IdentityBlacklist::hasLicense($licenseNumber)) {
            abort(403, 'This license number cannot be used to register. Contact iTrike support.');
        }
        if (DriverProfile::where('license_number', $licenseNumber)->exists()) {
            throw ValidationException::withMessages(['license_number' => 'This license number is already registered to another driver.']);
        }

        $user = DB::transaction(function () use ($data, $licenseNumber, $request) {
            $user = $this->createUser($data, UserRole::DRIVER);
            DriverProfile::create([
                'user_id' => $user->id,
                'license_number' => $licenseNumber,
                'license_expiration_date' => $data['license_expiration_date'],
                'verification_status' => 'DRAFT',
            ]);
            $this->recordConsent($user, $request);

            return $user;
        });

        return $this->tokenResponse($user, $data['device_fingerprint'], 201);
    }

    /** POST /auth/login with a password or an OTP. `app` limits the role: rider, customer, toda (presidents) or admin. */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone_number' => self::PHONE_RULE,
            'password' => ['required_without:otp', 'nullable', 'string'],
            'otp' => ['required_without:password', 'nullable', 'digits:6'],
            'app' => ['nullable', 'in:rider,customer,toda,admin'],
            'device_fingerprint' => ['nullable', 'string', 'max:255'],
            // The texted code that confirms a password sign-in on a new phone.
            'device_code' => ['nullable', 'digits:6'],
        ], self::PHONE_MESSAGE);

        $throttleKey = 'app-login|'.Str::lower($data['phone_number']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            throw ValidationException::withMessages([
                'phone_number' => 'Too many attempts. Try again in '.RateLimiter::availableIn($throttleKey).' seconds.',
            ]);
        }

        $usesOtp = filled($data['otp'] ?? null);
        if (! $usesOtp) {
            PasswordAttemptLimit::check($data['phone_number']);
        }
        $user = User::where('phone_number', $data['phone_number'])->where('is_active', true)->first();
        $valid = $user && ($usesOtp
            ? $this->otp->verifyOtp($data['phone_number'], $data['otp'])
            : Hash::check($data['password'], $user->password));

        if (! $valid) {
            RateLimiter::hit($throttleKey, 300);
            if (! $usesOtp) {
                PasswordAttemptLimit::failed($data['phone_number']);
            }
            throw ValidationException::withMessages([
                'phone_number' => $usesOtp
                    ? 'That code is wrong or has expired. Request a new one.'
                    : 'That phone number and password do not match an active account.',
            ]);
        }

        $allowed = match ($data['app'] ?? null) {
            'rider' => [UserRole::DRIVER],
            'customer' => [UserRole::PASSENGER],
            // TODA presidents vet drivers over the API (Task 3.3); they must ask for it explicitly.
            'toda' => [UserRole::TODA_PRESIDENT],
            'admin' => [UserRole::SUPER_ADMIN, UserRole::ADMIN],
            default => [UserRole::DRIVER, UserRole::PASSENGER],
        };
        if (! $user->hasRole(...$allowed)) {
            throw ValidationException::withMessages(['phone_number' => 'This account cannot sign in to this app.']);
        }

        $device = $data['device_fingerprint'] ?? $request->header('X-Device-Fingerprint');

        // App accounts: a password alone is not enough on a phone the account has not used.
        // A texted code proves the SIM is in this phone, and the phone is trusted from then on.
        // Store reviewer accounts (flagged by an admin for App Store / Google Play review abroad) skip the code.
        $isAppAccount = $user->hasRole(UserRole::DRIVER, UserRole::PASSENGER);
        // Staff accounts (admins, TODA presidents) need both factors on every API sign-in, like the portal:
        // the password first, then a texted code. A texted code alone never signs them in.
        if (! $isAppAccount && $usesOtp) {
            RateLimiter::hit($throttleKey, 300);
            throw ValidationException::withMessages(['password' => 'Sign in with your password. We will text you a code next.']);
        }
        $newDeviceByPassword = ! $usesOtp && $isAppAccount && ! $this->isTrustedDevice($user, $device);
        $needsTextedCode = ! $isAppAccount || ($newDeviceByPassword && ! $user->is_store_reviewer);
        if ($needsTextedCode) {
            if (! filled($data['device_code'] ?? null)) {
                $sent = $this->otp->sendOtp($user->phone_number, $request->ip());

                return response()->json([
                    'otp_required' => true,
                    'message' => ($isAppAccount ? 'This phone is new to your account. ' : '')
                        .'Enter the code we texted to '.self::maskPhone($user->phone_number).'.',
                    'phone_hint' => self::maskPhone($user->phone_number),
                    ...Arr::only($sent, ['expires_in', 'mock_code']),
                ], 202);
            }
            if (! $this->otp->verifyOtp($user->phone_number, $data['device_code'])) {
                RateLimiter::hit($throttleKey, 300);
                throw ValidationException::withMessages(['device_code' => 'That code is wrong or has expired. Request a new one.']);
            }
        }

        RateLimiter::clear($throttleKey);
        if ($isAppAccount) {
            if ($user->is_store_reviewer) {
                app(ActivityLoggerService::class)->log('store_reviewer_signed_in', $user, null, [
                    'app' => $data['app'] ?? null,
                    'with_otp' => $usesOtp,
                    'skipped_device_code' => $newDeviceByPassword,
                ]);
            }
            $this->trustDevice($user, $device);
        }

        return $this->tokenResponse($user, $device);
    }

    /** POST /auth/fcm-token */
    public function updateFcmToken(Request $request): JsonResponse
    {
        $data = $request->validate(['fcm_token' => ['required', 'string', 'max:4096']]);
        $user = $request->user();
        if ($user->fcm_token !== $data['fcm_token']) {
            // One phone, one account: whoever used this phone before must not get their messages here.
            User::withoutGlobalScopes()->where('fcm_token', $data['fcm_token'])->whereKeyNot($user->id)->update(['fcm_token' => null]);
            $user->update(['fcm_token' => $data['fcm_token']]);
        }

        return response()->json(['message' => 'Push notifications are set up for this device.']);
    }

    /** GET /auth/me: profile, current TODA membership and active vehicle. */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $payload = self::userPayload($user);

        if ($user->hasRole(UserRole::DRIVER)) {
            $profile = $user->driverProfile;
            $membership = $user->todaMemberships()->where('is_active', true)->with('toda:id,name,code')->latest()->first();
            $vehicle = $user->vehicles()->where('is_active', true)->latest()->first();

            $payload += [
                // toArray() applies the Y-m-d date casts (->only() would leak UTC timestamps).
                'driver_profile' => $profile ? Arr::only($profile->toArray(), ['driver_code', 'license_number', 'license_expiration_date', 'verification_status', 'rejection_reason', 'rating_avg', 'total_trips']) : null,
                'toda_membership' => $membership ? [
                    'toda_id' => $membership->toda_id,
                    'toda_name' => $membership->toda?->name,
                    'toda_code' => $membership->toda?->code,
                    'body_number' => $membership->body_number,
                    'approved_at' => $membership->approved_at,
                ] : null,
                'active_vehicle' => $vehicle ? Arr::only($vehicle->toArray(), ['id', 'plate_number', 'make_model', 'mtop_number', 'mtop_expiration_date']) : null,
            ];
        }

        if ($user->hasRole(UserRole::PASSENGER)) {
            $payload += self::passengerDetails($user);
        }

        return response()->json($payload);
    }

    /**
     * The passenger's own sign-up details and profile, for the app's Account screens.
     * Also returned by PATCH /me/profile.
     */
    public static function passengerDetails(User $user): array
    {
        return [
            'email' => $user->email,
            'birth_date' => $user->birth_date?->format('Y-m-d'),
            'sex' => $user->sex,
            'preferences' => PassengerAccountController::preferences($user),
            // Phase 47: Pasada Dash, off until an admin turns it on.
            'game_enabled' => SystemConfiguration::where('key', 'GAME_ENABLED')->value('value') === '1',
            'passenger_profile' => $user->passengerProfile?->only([
                'kyc_tier', 'discount_type', 'discount_id_verified', 'discount_expires_on', 'no_show_strike_count', 'is_suspended',
                'address_street', 'address_barangay', 'address_city',
            ]),
        ];
    }

    /** POST /auth/logout */
    public function logout(Request $request): JsonResponse
    {
        $data = $request->validate(['fcm_token' => ['nullable', 'string', 'max:4096']]);
        $user = $request->user();
        // No more pushes to this phone. When the app names its token and the account has moved to
        // another phone since, that other phone keeps getting them.
        if ($user->fcm_token && ($data['fcm_token'] ?? $user->fcm_token) === $user->fcm_token) {
            $user->update(['fcm_token' => null]);
        }
        $user->currentAccessToken()->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    /**
     * Shared sign-up guards: device cap, the OTP, then whether the number is taken.
     * The "already has an account" answer comes only after the code is verified, so it goes
     * only to whoever holds the phone; anyone else just gets "wrong code" (VULN-007).
     */
    private function assertCanRegister(array $data): void
    {
        $accountsOnDevice = User::where('device_fingerprint', $data['device_fingerprint'])->where('is_delete', false)->count();
        if ($accountsOnDevice >= self::MAX_ACCOUNTS_PER_DEVICE) {
            abort(403, 'This phone already has the maximum of '.self::MAX_ACCOUNTS_PER_DEVICE.' iTrike accounts.');
        }

        if (! $this->otp->verifyOtp($data['phone_number'], $data['otp'])) {
            throw ValidationException::withMessages(['otp' => 'That code is wrong or has expired. Request a new one.']);
        }

        if (User::withoutGlobalScopes()->where('phone_number', $data['phone_number'])->exists()) {
            throw ValidationException::withMessages(['phone_number' => 'This number already has an iTrike account. Sign in instead.']);
        }
    }

    private function createUser(array $data, UserRole $role): User
    {
        $user = User::create([
            ...PersonName::attributes($data),
            'phone_number' => $data['phone_number'],
            'phone_verified_at' => now(),
            'email' => isset($data['email']) ? Str::lower(trim($data['email'])) : null,
            'birth_date' => $data['birth_date'] ?? null,
            'sex' => $data['sex'] ?? null,
            'password' => Hash::make($data['password']),
            'role' => $role,
            'device_fingerprint' => $data['device_fingerprint'],
        ]);
        // Signed up with a texted code on this phone, so it is trusted.
        $this->trustDevice($user, $data['device_fingerprint']);

        return $user;
    }

    /** The sign-up phone, or one that has passed a texted code before. */
    private function isTrustedDevice(User $user, ?string $device): bool
    {
        if (! filled($device)) {
            return false;
        }

        return $device === $user->device_fingerprint
            || UserTrustedDevice::where('user_id', $user->id)->where('device_fingerprint', $device)->exists();
    }

    private function trustDevice(User $user, ?string $device): void
    {
        if (filled($device)) {
            UserTrustedDevice::updateOrCreate(['user_id' => $user->id, 'device_fingerprint' => $device], ['last_used_at' => now()]);
        }
    }

    /** +639171234567 => +63 917 ••• 4567 */
    private static function maskPhone(string $phone): string
    {
        return '+63 '.substr($phone, 3, 3).' ••• '.substr($phone, -4);
    }

    /**
     * RA 10173 (Data Privacy Act) consent records with IP and user agent: one for the privacy
     * notice and one for the Terms of Service, each with the version the user accepted.
     */
    private function recordConsent(User $user, Request $request): void
    {
        // The version published in the portal, or the one the apps ship with when none is published.
        $legal = app(LegalContentService::class);
        foreach (['PRIVACY_POLICY' => $legal->currentVersion('PRIVACY_POLICY'), 'TERMS_OF_SERVICE' => $legal->currentVersion('TERMS_OF_SERVICE')] as $type => $version) {
            UserConsent::create([
                'user_id' => $user->id,
                'consent_type' => $type,
                'policy_version' => $version,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'consented_at' => now(),
            ]);
        }
    }

    private function tokenResponse(User $user, ?string $deviceName, int $status = 200): JsonResponse
    {
        $token = ApiTokens::issue($user, Str::limit($deviceName ?: 'itrike-app', 100, ''));

        return response()->json(['token' => $token, 'user' => self::userPayload($user)], $status);
    }

    public static function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'full_name' => $user->full_name,
            'first_name' => $user->first_name,
            'middle_name' => $user->middle_name,
            'last_name' => $user->last_name,
            'phone_number' => $user->phone_number,
            'role' => $user->role->value,
            'toda_id' => $user->toda_id,
            // Tags the apps' error reports by town (Phase 32.1): a driver's TODA town, else null.
            'town' => $user->hasRole(UserRole::DRIVER)
                ? Toda::whereIn('id', $user->todaMemberships()->where('is_active', true)->select('toda_id'))->value('lgu_municipality')
                : null,
        ];
    }
}
