<?php

namespace App\Support;

/**
 * Sends a live update without ever failing the request: when Reverb is down, the error is
 * logged and the apps fall back to polling.
 *
 * Use this, not rescue(fn () => broadcast($event)). broadcast() returns a PendingBroadcast that
 * only sends when it is destroyed, and an arrow function hands it back out of rescue(), so it
 * was sent (and failed) after rescue's try had already ended.
 */
final class SafeBroadcast
{
    public static function send(object $event): void
    {
        rescue(function () use ($event): void {
            broadcast($event);
        }, report: true);
    }
}
