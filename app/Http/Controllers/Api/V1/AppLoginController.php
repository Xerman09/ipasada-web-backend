<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Phone + password sign-in for the rider and passenger apps. Issues a Sanctum token.
 * Phase 2 adds OTP sign-in alongside this.
 */
class AppLoginController extends Controller
{
    private const APP_ROLES = [UserRole::DRIVER, UserRole::PASSENGER];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone_number' => ['required', 'string', 'regex:/^\+639\d{9}$/'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'app' => ['nullable', 'in:rider,customer'],
        ]);

        $throttleKey = 'app-login|'.Str::lower($data['phone_number']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            throw ValidationException::withMessages([
                'phone_number' => 'Too many attempts. Try again in '.RateLimiter::availableIn($throttleKey).' seconds.',
            ]);
        }

        $user = User::where('phone_number', $data['phone_number'])->where('is_active', true)->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($throttleKey, 300);
            throw ValidationException::withMessages(['phone_number' => 'That phone number and password do not match an active account.']);
        }

        $expected = match ($data['app'] ?? null) {
            'rider' => [UserRole::DRIVER],
            'customer' => [UserRole::PASSENGER],
            default => self::APP_ROLES,
        };
        if (! $user->hasRole(...$expected)) {
            throw ValidationException::withMessages(['phone_number' => 'This account cannot sign in to this app.']);
        }

        RateLimiter::clear($throttleKey);
        $token = $user->createToken($data['device_name'] ?? 'itrike-app')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'full_name' => $user->full_name,
                'phone_number' => $user->phone_number,
                'role' => $user->role->value,
                'toda_id' => $user->toda_id,
            ],
        ]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Signed out.']);
    }
}
