<?php

namespace App\Support;

use App\Models\User;

/**
 * Push and SMS text in the person's saved language (users.locale).
 *
 * Messages are written in English with {placeholders}; the translation lives in
 * lang/{locale}.json keyed by that exact English, the same scheme the mobile apps use
 * (text.fil.ts). A language or line that is missing falls back to English, so a message is
 * never blank. Placeholder values that are themselves known English lines (a document name,
 * a ride-check reason) are translated too; names, places and amounts are left as they are.
 */
final class Text
{
    public const FALLBACK = 'en';

    /** @var array<string, array<string, string>> */
    private static array $lines = [];

    /** @param  User|string|null  $who  the reader, or their locale */
    public static function for(User|string|null $who, string $english, array $vars = []): string
    {
        $locale = $who instanceof User ? $who->locale : $who;
        $lines = self::lines($locale ?: self::FALLBACK);
        $text = $lines[$english] ?? $english;

        $replace = [];
        foreach ($vars as $name => $value) {
            $value = (string) ($value ?? '');
            $replace['{'.$name.'}'] = $lines[$value] ?? $value;
        }

        return strtr($text, $replace);
    }

    /**
     * Marks English that reaches Text::for() later (a title kept in a variable, a match arm), so
     * the translation test finds it. Returns the text unchanged.
     */
    public static function msg(string $english): string
    {
        return $english;
    }

    /** @return array<string, string> English => translation; empty for English or an unknown locale */
    public static function lines(string $locale): array
    {
        if ($locale === self::FALLBACK || ! preg_match('/^[a-z]{2,3}$/', $locale)) {
            return [];
        }

        return self::$lines[$locale] ??= (static function () use ($locale): array {
            $path = lang_path($locale.'.json');

            return is_file($path) ? (array) json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : [];
        })();
    }
}
