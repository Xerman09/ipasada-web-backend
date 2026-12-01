<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * Counts the minutes a driver is online, from trip GPS fixes and queue heartbeats. A Redis key
 * per driver per clock minute makes sure each minute is counted once however many signals arrive.
 * Never throws: a failure here must not stop a GPS fix or a heartbeat.
 */
class DriverActivityTracker
{
    public function touch(string $driverId, ?Carbon $at = null): void
    {
        rescue(function () use ($driverId, $at) {
            $at = ($at ?? now())->copy()->timezone('Asia/Manila');
            $minuteKey = "driver:online-minute:{$driverId}:".$at->format('YmdHi');
            if (! Redis::set($minuteKey, 1, 'EX', 120, 'NX')) {
                return; // this minute is already counted
            }
            $day = $at->toDateString();
            $now = now();
            DB::table('driver_activity_days')->upsert(
                [['id' => (string) Str::uuid(), 'driver_id' => $driverId, 'day' => $day, 'online_minutes' => 1, 'created_at' => $now, 'updated_at' => $now]],
                ['driver_id', 'day'],
                ['online_minutes' => DB::raw('online_minutes + 1'), 'updated_at' => $now],
            );
        }, report: true);
    }
}
