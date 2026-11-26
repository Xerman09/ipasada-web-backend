<?php

namespace App\Console\Commands;

use App\Services\ActivityLoggerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * NPC / RA 10173 (Data Privacy Act) retention (Task 7.3), scheduled daily in routes/console.php.
 *
 * Deletes GPS breadcrumbs (trip_location_tracks) older than 90 days, except for trips
 * with an SOS incident, which are kept as evidence. Equivalent to:
 *
 *   DELETE FROM trip_location_tracks
 *   WHERE recorded_at < NOW() - INTERVAL 90 DAY
 *     AND trip_id NOT IN (SELECT trip_id FROM sos_incidents WHERE trip_id IS NOT NULL);
 *
 * run in batches so a large table is not locked for long.
 */
class PurgeTelemetry extends Command
{
    protected $signature = 'itrike:purge-telemetry {--dry-run : Count what would be deleted without deleting}';

    protected $description = 'Delete GPS track points older than 90 days, keeping SOS-linked trips (RA 10173)';

    public const RETENTION_DAYS = 90;

    public const BATCH = 5000;

    public function handle(ActivityLoggerService $logger): int
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);

        // NOT EXISTS is the NOT IN of the checklist without its NULL pitfall, and uses the index.
        $where = 'recorded_at < ? AND NOT EXISTS (
            SELECT 1 FROM sos_incidents s WHERE s.trip_id = trip_location_tracks.trip_id
        )';

        $eligible = (int) DB::selectOne("SELECT COUNT(*) AS n FROM trip_location_tracks WHERE {$where}", [$cutoff])->n;
        $kept = (int) DB::selectOne(
            'SELECT COUNT(*) AS n FROM trip_location_tracks t WHERE t.recorded_at < ? AND EXISTS (SELECT 1 FROM sos_incidents s WHERE s.trip_id = t.trip_id)',
            [$cutoff],
        )->n;

        if ($this->option('dry-run')) {
            $this->info("[dry run] {$eligible} track point(s) older than ".self::RETENTION_DAYS." days would be deleted; {$kept} kept for SOS incidents.");

            return self::SUCCESS;
        }

        $deleted = 0;
        do {
            $batch = DB::delete("DELETE FROM trip_location_tracks WHERE {$where} LIMIT ".self::BATCH, [$cutoff]);
            $deleted += $batch;
        } while ($batch === self::BATCH);

        $logger->log('telemetry_purged', null, null, [
            'deleted' => $deleted, 'kept_for_sos' => $kept, 'older_than' => $cutoff->toIso8601String(), 'retention_days' => self::RETENTION_DAYS,
        ]);
        $this->info("Deleted {$deleted} track point(s) older than ".self::RETENTION_DAYS." days; {$kept} kept for SOS incidents.");

        return self::SUCCESS;
    }
}
