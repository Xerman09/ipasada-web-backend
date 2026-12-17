<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Phase 40.1: when a trip step really happened. The rider app saves boarded, dropped off and
 * finished on the phone when there is no signal and sends them later, with happened_at set to
 * the tap. The record should show the real time, not when the signal came back.
 *
 * The phone's clock is not trusted far: the time is kept only when it is at most MAX_DELAY
 * old, not in the future, and not before the step that came before it. Otherwise the server's
 * time is used. Arriving at the pickup never uses it: the passenger's 5-minute wait starts when
 * they can be told, which is when the server hears of it.
 */
final class StepTime
{
    public const MAX_DELAY_MINUTES = 180;

    /** Saved steps sent this long after the tap are logged, for disputes. */
    public const LOG_AFTER_SECONDS = 120;

    public static function rules(): array
    {
        return ['happened_at' => ['nullable', 'date']];
    }

    /** The step's time: the phone's happened_at when it is believable, else now. */
    public static function of(Request $request, ?\DateTimeInterface $notBefore = null): Carbon
    {
        $now = now();
        $sent = $request->input('happened_at');
        if (! is_string($sent) || $sent === '') {
            return $now;
        }

        try {
            $at = Carbon::parse($sent)->setTimezone($now->getTimezone());
        } catch (\Throwable) {
            return $now;
        }

        if ($at->greaterThan($now) || $at->lessThan($now->copy()->subMinutes(self::MAX_DELAY_MINUTES))) {
            return $now;
        }
        if ($notBefore !== null && $at->lessThan(CarbonImmutable::instance($notBefore))) {
            return Carbon::instance($notBefore);
        }

        return $at;
    }

    /** Seconds between the step and the server hearing of it. */
    public static function delay(Carbon $at): int
    {
        return (int) max(0, $at->diffInSeconds(now(), true));
    }
}
