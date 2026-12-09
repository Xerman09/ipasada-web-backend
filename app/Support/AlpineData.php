<?php

namespace App\Support;

/**
 * Values for Alpine expressions in Blade, written as plain JSON: @alpine($value).
 *
 * The portal runs Alpine's CSP build, which reads expressions with its own parser instead of eval.
 * Laravel's @js() writes arrays as JSON.parse('...'), and the CSP build may not call globals such
 * as JSON, so it cannot be used there. Plain JSON is a valid expression for that parser. The
 * result is HTML-escaped for the attribute; the browser turns &quot; back into " before Alpine
 * reads it.
 */
final class AlpineData
{
    public static function encode(mixed $value): string
    {
        return e(json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }
}
