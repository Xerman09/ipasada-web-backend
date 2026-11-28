<?php

namespace App\Support;

/**
 * First, middle and last name as typed in the apps, and the full name built from them.
 * Letters (Ñ and accents included), spaces, periods, apostrophes and hyphens are allowed:
 * "Ma. Niña", "Dela Cruz-O'Neil".
 */
final class PersonName
{
    private const REGEX = "/^[\\pL\\pM][\\pL\\pM .'\\-]*$/u";

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        $name = ['string', 'max:50', 'regex:'.self::REGEX];

        return [
            'first_name' => ['required', ...$name],
            'middle_name' => ['nullable', ...$name],
            'last_name' => ['required', ...$name],
        ];
    }

    public const MESSAGES = [
        'first_name.regex' => 'Use letters only in your first name.',
        'middle_name.regex' => 'Use letters only in your middle name.',
        'last_name.regex' => 'Use letters only in your last name.',
    ];

    /**
     * Tidied parts plus full_name, ready for User::create/update.
     *
     * @return array{first_name: ?string, middle_name: ?string, last_name: ?string, full_name: string}
     */
    public static function attributes(array $data): array
    {
        $first = self::clean($data['first_name'] ?? null);
        $middle = self::clean($data['middle_name'] ?? null);
        $last = self::clean($data['last_name'] ?? null);

        return [
            'first_name' => $first,
            'middle_name' => $middle,
            'last_name' => $last,
            'full_name' => implode(' ', array_filter([$first, $middle, $last])),
        ];
    }

    /** Trims and collapses inner spaces; null for an empty value. */
    public static function clean(?string $value): ?string
    {
        $value = preg_replace('/\s+/u', ' ', trim((string) $value));

        return $value === '' ? null : $value;
    }
}
