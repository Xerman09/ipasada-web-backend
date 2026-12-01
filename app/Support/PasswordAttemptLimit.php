<?php

namespace App\Support;

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A daily cap on wrong passwords for one phone number, from any IP. The 5-per-5-minutes limit is
 * per phone and IP, so someone with many IPs could keep guessing; this stops that at 30 a day.
 * Only password tries count: signing in with a texted code (app) still works, so the owner is
 * not locked out of the apps by someone else's guessing.
 */
final class PasswordAttemptLimit
{
    public const MAX_PER_DAY = 30;

    public static function key(string $phone): string
    {
        return 'password-daily|'.Str::lower($phone);
    }

    /** @throws ValidationException when the number had too many wrong passwords today */
    public static function check(string $phone, string $field = 'phone_number', string $hint = 'Sign in with a texted code instead, or try again tomorrow.'): void
    {
        if (RateLimiter::tooManyAttempts(self::key($phone), self::MAX_PER_DAY)) {
            throw ValidationException::withMessages([$field => 'Too many wrong passwords for this number today. '.$hint]);
        }
    }

    public static function failed(string $phone): void
    {
        RateLimiter::hit(self::key($phone), 86400);
    }
}
