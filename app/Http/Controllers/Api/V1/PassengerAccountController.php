<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PassengerProfile;
use App\Support\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The passenger's own account, from the app's Account tab.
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
}
