<?php

namespace App\Jobs;

use App\Events\TerminalQueueUpdated;
use App\Models\TerminalQueue;
use App\Services\TerminalQueueService;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Queue heartbeat and geofence watchdog (Task 4.3), scheduled every minute.
 *
 * A WAITING driver is taken out of line (OFFLINE, everyone behind moves up) when
 * their newest heartbeat is more than 2 minutes old, or their latest GPS fix in
 * Redis (driver:location:{id}) is outside the terminal's geofence.
 *
 * Runs synchronously from the scheduler (no queue worker needed).
 */
class VerifyQueuedDriversGeofenceJob
{
    use Dispatchable;

    public const HEARTBEAT_TIMEOUT_SECONDS = 120;

    public function handle(TerminalQueueService $queue): array
    {
        $removed = ['stale' => 0, 'outside' => 0];
        $touchedTerminals = [];

        TerminalQueue::with('terminal')->where('status', 'WAITING')->orderBy('queue_position')
            ->get()
            ->each(function (TerminalQueue $entry) use ($queue, &$removed, &$touchedTerminals) {
                [$why, $notes] = $this->problem($entry, $queue);
                if ($why === null) {
                    return;
                }

                // Only a still-WAITING slot is removed; one offered a trip meanwhile is left alone.
                if ($queue->removeFromQueue($entry, 'EXITED_GEOFENCE_AUTO_REMOVED', $notes, 'OFFLINE', ['WAITING'])) {
                    $removed[$why]++;
                    $touchedTerminals[$entry->terminal_id] = true;
                }
            });

        foreach (array_keys($touchedTerminals) as $terminalId) {
            TerminalQueueUpdated::safeDispatch($terminalId, 'auto_removed');
        }

        return $removed;
    }

    /** @return array{0: 'stale'|'outside'|null, 1: ?string} */
    private function problem(TerminalQueue $entry, TerminalQueueService $queue): array
    {
        $ping = $this->latestPing($entry->driver_id);

        // The newest of the queue heartbeat and the last GPS fix counts.
        $lastSeen = collect([$entry->last_heartbeat_at, $ping['at'] ?? null])->filter()->max();
        $age = $lastSeen ? (int) $lastSeen->diffInSeconds(now(), true) : null;
        if ($age === null || $age > self::HEARTBEAT_TIMEOUT_SECONDS) {
            return ['stale', $age === null ? 'No heartbeat received.' : "No heartbeat for {$age} seconds."];
        }

        if ($ping && $entry->terminal) {
            $distance = $queue->distanceMeters($entry->terminal, new Point($ping['lat'], $ping['lng'], 4326));
            // QR check-ins get the drift allowance, or indoor GPS would remove them at once.
            $limit = TerminalQueueService::allowedDistance($entry->terminal, $entry->check_in_method ?? 'GPS');
            if ($distance !== null && $distance > $limit) {
                return ['outside', sprintf('Left the terminal geofence (%d m away, limit %d m).', (int) round($distance), $limit)];
            }
        }

        return [null, null];
    }

    /** @return array{lat: float, lng: float, at: Carbon}|null */
    private function latestPing(string $driverId): ?array
    {
        $raw = rescue(fn () => Redis::get(sprintf(TerminalQueueService::LOCATION_KEY, $driverId)), null, report: false);
        $data = $raw ? json_decode($raw, true) : null;

        if (! isset($data['lat'], $data['lng'])) {
            return null;
        }

        return ['lat' => (float) $data['lat'], 'lng' => (float) $data['lng'], 'at' => isset($data['at']) ? Carbon::parse($data['at']) : null];
    }
}
