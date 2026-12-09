<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Nightly backups: the database as gzipped SQL (written in PHP, so it needs no mysqldump binary
 * and works the same on Windows and Linux) and the private document vault as a zip when it is on
 * local disk (an S3 vault relies on the bucket's own versioning). Old backups are pruned.
 *
 * With BACKUP_COPY_DISK set, every backup is also copied to that disk (another machine or S3), so
 * losing the server does not lose the backups. A failed copy keeps the local backup and alerts.
 *
 * checkRestore() loads the newest dump into a scratch database, compares row counts with the live
 * database and drops it again: a backup is only trusted once it has been restored. It reads the
 * off-server copy when there is one, which proves the copy can be restored too.
 */
class BackupService
{
    public const ROWS_PER_INSERT = 250;

    public function __construct(private ActivityLoggerService $logger) {}

    /** @return array{database: string, database_bytes: int, vault: ?string, vault_bytes: ?int, pruned: int, copied_to: ?string, copy_error: ?string} */
    public function run(): array
    {
        $stamp = now()->format('Ymd-His');
        $dir = trim(config('operations.backups.path'), '/');
        $disk = Storage::disk(config('operations.backups.disk'));

        try {
            $tmp = tempnam(sys_get_temp_dir(), 'ipasada-db');
            $this->dumpDatabase($tmp);
            $dbName = "{$dir}/ipasada-db-{$stamp}.sql.gz";
            $disk->writeStream($dbName, $in = fopen($tmp, 'rb'));
            fclose($in);
            $dbBytes = filesize($tmp);
            @unlink($tmp);

            [$vaultName, $vaultBytes] = $this->archiveVault("{$dir}/ipasada-vault-{$stamp}.zip");
            $pruned = $this->prune(config('operations.backups.disk'));
        } catch (\Throwable $e) {
            $this->logger->log('backup_failed', null, null, ['error' => Str::limit($e->getMessage(), 300)]);
            throw $e;
        }

        [$copiedTo, $copyError] = $this->copyOffServer(array_filter([$dbName, $vaultName]));

        $result = ['database' => $dbName, 'database_bytes' => $dbBytes, 'vault' => $vaultName, 'vault_bytes' => $vaultBytes, 'pruned' => $pruned,
            'copied_to' => $copiedTo, 'copy_error' => $copyError];
        $this->logger->log('backup_completed', null, null, $result);

        return $result;
    }

    /** The off-server disk, or null when backups are not copied. */
    public static function copyDisk(): ?string
    {
        $copy = config('operations.backups.copy_disk');

        return $copy && $copy !== config('operations.backups.disk') ? $copy : null;
    }

    /**
     * Copies the new files to the off-server disk and prunes old copies there. Never throws: the
     * local backup is still good, so a failed copy is logged and alerted instead.
     *
     * @param  list<string>  $files
     * @return array{0: ?string, 1: ?string} the disk copied to, and the error if it failed
     */
    private function copyOffServer(array $files): array
    {
        $copy = self::copyDisk();
        if (! $copy) {
            return [null, null];
        }

        try {
            $from = Storage::disk(config('operations.backups.disk'));
            $to = Storage::disk($copy);
            foreach ($files as $file) {
                $to->writeStream($file, $in = $from->readStream($file));
                if (is_resource($in)) {
                    fclose($in);
                }
                if ($to->size($file) !== $from->size($file)) {
                    throw new RuntimeException("{$file} has a different size on {$copy}.");
                }
            }
            $this->prune($copy);

            return [$copy, null];
        } catch (\Throwable $e) {
            $error = Str::limit($e->getMessage(), 300);
            $this->logger->log('backup_copy_failed', null, null, ['disk' => $copy, 'error' => $error]);
            AlertService::problem('backup-copy', 'Backups were not copied off the server',
                "Last night's backup was saved on the server but could not be copied to {$copy}: {$error}");

            return [null, $error];
        }
    }

    /** Backups on the backup disk (or another), newest first. @return list<array{path: string, bytes: int, at: Carbon}> */
    public function list(?string $diskName = null): array
    {
        $disk = Storage::disk($diskName ?? config('operations.backups.disk'));

        return collect($disk->files(trim(config('operations.backups.path'), '/')))
            ->filter(fn ($f) => preg_match('/ipasada-(db|vault)-\d{8}-\d{6}\.(sql\.gz|zip)$/', $f))
            ->map(fn ($f) => ['path' => $f, 'bytes' => $disk->size($f), 'at' => Carbon::createFromFormat('Ymd-His', substr(preg_replace('/\.(sql\.gz|zip)$/', '', $f), -15))])
            ->sortByDesc('at')->values()->all();
    }

    /**
     * Restores the newest database dump into "<database>_restore_check" and compares every
     * table's row count with the live database (live rows written since the backup may be more).
     *
     * @return array{file: string, disk: string, tables: int, rows: int, mismatches: list<string>}
     */
    public function checkRestore(): array
    {
        $source = self::copyDisk() ?? config('operations.backups.disk');
        $latest = collect($this->list($source))->first(fn ($b) => str_ends_with($b['path'], '.sql.gz'))
            ?? throw new RuntimeException("There is no database backup on the {$source} disk to check yet.");
        $live = DB::connection()->getDatabaseName();
        $scratch = $live.'_restore_check';
        $pdo = DB::connection()->getPdo();

        try {
            $pdo->exec("DROP DATABASE IF EXISTS `{$scratch}`");
            $pdo->exec("CREATE DATABASE `{$scratch}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("USE `{$scratch}`");

            $tmp = tempnam(sys_get_temp_dir(), 'ipasada-restore');
            file_put_contents($tmp, Storage::disk($source)->readStream($latest['path']));
            $gz = gzopen($tmp, 'rb');
            $statement = '';
            while (($line = gzgets($gz)) !== false) {
                $statement .= $line;
                if (str_ends_with(rtrim($line), ';')) {
                    $pdo->exec($statement);
                    $statement = '';
                }
            }
            gzclose($gz);
            @unlink($tmp);

            $restored = collect($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN));
            $rows = 0;
            $mismatches = [];
            foreach ($restored as $table) {
                $got = (int) $pdo->query("SELECT COUNT(*) FROM `{$scratch}`.`{$table}`")->fetchColumn();
                $now = (int) $pdo->query("SELECT COUNT(*) FROM `{$live}`.`{$table}`")->fetchColumn();
                $rows += $got;
                // The backup cannot hold MORE rows than live, except where data was deleted since.
                if ($got > $now && ! in_array($table, ['system_activity_logs', 'trip_location_tracks', 'failed_jobs', 'lost_items', 'cache', 'cache_locks', 'jobs'], true)) {
                    $mismatches[] = "{$table}: {$got} in backup, {$now} live";
                }
            }
            $missing = collect($this->tables())->diff($restored)->values()->all();
            foreach ($missing as $table) {
                $mismatches[] = "{$table}: missing from the backup";
            }
        } finally {
            $pdo->exec("USE `{$live}`");
            $pdo->exec("DROP DATABASE IF EXISTS `{$scratch}`");
        }

        $result = ['file' => $latest['path'], 'disk' => $source, 'tables' => $restored->count(), 'rows' => $rows, 'mismatches' => $mismatches];
        $this->logger->log($mismatches ? 'backup_restore_check_failed' : 'backup_restore_checked', null, null, $result);

        return $result;
    }

    /** Writes the whole database as gzipped SQL: CREATE TABLE statements, then batched INSERTs. */
    public function dumpDatabase(string $file): void
    {
        $pdo = DB::connection()->getPdo();
        $gz = gzopen($file, 'wb6');
        gzwrite($gz, "-- iPasada database backup\n-- Made ".now()->toIso8601String()."\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

        foreach ($this->tables() as $table) {
            $create = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(\PDO::FETCH_NUM)[1];
            gzwrite($gz, "DROP TABLE IF EXISTS `{$table}`;\n".preg_replace('/\R/', ' ', $create).";\n");

            // Binary and spatial columns as hex, so geometry and blobs survive unchanged.
            // Generated columns are rebuilt by MySQL and cannot be inserted, so they are left out.
            $columns = collect($pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(\PDO::FETCH_ASSOC))
                ->reject(fn ($c) => str_contains(strtoupper((string) $c['Extra']), 'GENERATED'))->values();
            $select = $columns->map(fn ($c) => preg_match('/blob|binary|geometry|point|polygon|linestring|geography/i', $c['Type'])
                ? "HEX(`{$c['Field']}`) AS `{$c['Field']}`" : "`{$c['Field']}`")->implode(', ');
            $hex = $columns->filter(fn ($c) => preg_match('/blob|binary|geometry|point|polygon|linestring|geography/i', $c['Type']))->pluck('Field')->flip();
            $names = $columns->map(fn ($c) => "`{$c['Field']}`")->implode(', ');

            $stmt = $pdo->prepare("SELECT {$select} FROM `{$table}`", [\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]);
            $stmt->execute();
            $batch = [];
            while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                $batch[] = '('.collect($row)->map(fn ($v, $k) => match (true) {
                    $v === null => 'NULL',
                    isset($hex[$k]) => $v === '' ? "''" : '0x'.$v,
                    default => $pdo->quote((string) $v),
                })->implode(',').')';
                if (count($batch) >= self::ROWS_PER_INSERT) {
                    gzwrite($gz, "INSERT INTO `{$table}` ({$names}) VALUES ".implode(',', $batch).";\n");
                    $batch = [];
                }
            }
            $stmt->closeCursor();
            if ($batch) {
                gzwrite($gz, "INSERT INTO `{$table}` ({$names}) VALUES ".implode(',', $batch).";\n");
            }
            gzwrite($gz, "\n");
        }

        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);
    }

    /** @return list<string> base tables of the live database */
    private function tables(): array
    {
        return collect(DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"))
            ->map(fn ($r) => array_values((array) $r)[0])->values()->all();
    }

    /** @return array{0: ?string, 1: ?int} */
    private function archiveVault(string $name): array
    {
        if (config('filesystems.disks.private_vault.driver') !== 'local' || ! class_exists(\ZipArchive::class)) {
            return [null, null];   // an S3 vault is protected by bucket versioning instead
        }
        $vault = Storage::disk('private_vault');
        $files = $vault->allFiles();
        if (! $files) {
            return [null, null];
        }

        $tmp = tempnam(sys_get_temp_dir(), 'ipasada-vault');
        $zip = new \ZipArchive;
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        foreach ($files as $f) {
            $zip->addFile($vault->path($f), $f);
        }
        $zip->close();

        Storage::disk(config('operations.backups.disk'))->writeStream($name, $in = fopen($tmp, 'rb'));
        fclose($in);
        $bytes = filesize($tmp);
        @unlink($tmp);

        return [$name, $bytes];
    }

    private function prune(string $diskName): int
    {
        $cutoff = now()->subDays(max(1, config('operations.backups.keep_days')));
        $disk = Storage::disk($diskName);
        $old = collect($this->list($diskName))->filter(fn ($b) => $b['at']->lt($cutoff))->pluck('path')->all();
        if ($old) {
            $disk->delete($old);
        }

        return count($old);
    }
}
