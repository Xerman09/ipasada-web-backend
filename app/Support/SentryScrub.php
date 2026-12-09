<?php

namespace App\Support;

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;

/**
 * Strips personal data from an error report before it leaves the server (Phase 32.2), like the
 * apps do: no user, no request body, cookies, headers or query string, and no phone numbers or
 * coordinates in messages. Adds the area (api, portal or console) as a tag.
 * Wired in config/sentry.php as before_send and before_breadcrumb.
 */
class SentryScrub
{
    /** Philippine mobile numbers as people and the API write them. */
    private const PHONE = '/(?:\+?63|\b0)9\d{2}[\s-]?\d{3}[\s-]?\d{4}\b/';

    /** Decimal coordinates with 4+ decimals (about 10 m). */
    private const COORD = '/-?\b\d{1,3}\.\d{4,}\b/';

    public static function text(string $text): string
    {
        return (string) preg_replace([self::PHONE, self::COORD], ['[phone]', '[coord]'], $text);
    }

    public static function event(Event $event, ?EventHint $hint = null): Event
    {
        $event->setUser(null);
        $event->setExtra([]);

        $request = $event->getRequest();
        if ($request !== []) {
            $event->setRequest(array_filter([
                'url' => isset($request['url']) ? self::text(strtok((string) $request['url'], '?')) : null,
                'method' => $request['method'] ?? null,
            ]));
        }

        if ($event->getMessage() !== null) {
            $event->setMessage(self::text($event->getMessage()));
        }
        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(self::text($exception->getValue()));
        }
        $event->setBreadcrumb(array_values(array_filter(array_map(self::breadcrumb(...), $event->getBreadcrumbs()))));

        $event->setTag('area', self::area());

        return $event;
    }

    public static function breadcrumb(Breadcrumb $crumb): ?Breadcrumb
    {
        if ($crumb->getMessage() !== null) {
            $crumb = $crumb->withMessage(self::text($crumb->getMessage()));
        }
        // Log breadcrumbs can carry whatever was logged (request input, phone numbers).
        foreach (array_keys($crumb->getMetadata()) as $key) {
            $crumb = $crumb->withoutMetadata($key);
        }

        return $crumb;
    }

    private static function area(): string
    {
        if (app()->runningInConsole()) {
            return 'console';
        }

        return rescue(fn () => request()->is('api/*') ? 'api' : 'portal', 'unknown', false);
    }
}
