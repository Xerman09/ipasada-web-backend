<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Philippine LTO plate formats used on for-hire (yellow) tricycle plates:
 * 123-ABC, 1234-AB and the older AB-1234. A space or no separator is also accepted.
 */
class ValidYellowPlateFormat implements ValidationRule
{
    private const PATTERNS = [
        '/^\d{3}[- ]?[A-Z]{3}$/',   // 123-ABC
        '/^\d{4}[- ]?[A-Z]{2}$/',   // 1234-AB
        '/^[A-Z]{2}[- ]?\d{4}$/',   // AB-1234 (legacy)
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || self::normalize($value) === null) {
            $fail('Enter the plate number as printed on the yellow plate, for example 123-ABC or 1234-AB.');
        }
    }

    /** Uppercase with a single hyphen between the digits and letters, or null when the format is invalid. */
    public static function normalize(string $plate): ?string
    {
        $plate = strtoupper(trim(preg_replace('/\s+/', ' ', $plate)));

        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $plate)) {
                return preg_replace('/^([A-Z]+|\d+)[- ]?/', '$1-', $plate);
            }
        }

        return null;
    }
}
