<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * App sign-in tokens (VULN-015). Each token carries the ability "role:<ROLE>" of the account
 * when it was issued, and is refused once the account has another role, so a token from
 * before a promotion never acts with the new role. Drivers and passengers keep the 90-day
 * sign-in (sanctum.expiration); staff (admins, TODA presidents and the like) get tokens that
 * end after sanctum.staff_expiration minutes (12 hours by default).
 */
class ApiTokens
{
    public static function issue(User $user, string $name): string
    {
        $expiresAt = self::isAppAccount($user) ? null : now()->addMinutes((int) config('sanctum.staff_expiration', 720));

        return $user->createToken($name, [self::ability($user)], $expiresAt)->plainTextToken;
    }

    /** Sanctum::authenticateAccessTokensUsing: Sanctum's own checks plus the role binding. */
    public static function accepts(PersonalAccessToken $token, bool $isValid): bool
    {
        $user = $token->tokenable;
        if (! $isValid || ! $user instanceof User) {
            return $isValid;
        }

        $abilities = (array) $token->abilities;
        if (in_array(self::ability($user), $abilities, true)) {
            return true;
        }

        // Tokens from before this change carry "*". Drivers and passengers keep theirs until
        // it runs out; staff sign in again, so every staff token has the short lifetime.
        return in_array('*', $abilities, true) && self::isAppAccount($user);
    }

    private static function ability(User $user): string
    {
        $role = $user->role;

        return 'role:'.($role instanceof UserRole ? $role->value : '');
    }

    private static function isAppAccount(User $user): bool
    {
        return $user->hasRole(UserRole::DRIVER, UserRole::PASSENGER);
    }
}
