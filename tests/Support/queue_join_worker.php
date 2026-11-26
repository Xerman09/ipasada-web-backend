<?php

/**
 * Child process for QueueConcurrencyTest: boots the app against the test database,
 * waits for a shared start time, then calls TerminalQueueService::joinQueue once.
 *
 * Usage: php tests/Support/queue_join_worker.php <driverId> <terminalId> <selfiePath> <startAtMicrotime>
 * Prints one JSON line: {"ok":true,"position":N} or {"ok":false,"error":"..."}.
 */

use App\Models\Terminal;
use App\Models\User;
use App\Services\TerminalQueueService;
use Illuminate\Contracts\Console\Kernel;
use MatanYadaev\EloquentSpatial\Objects\Point;

[, $driverId, $terminalId, $selfiePath, $startAt] = $argv;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || config('database.connections.mysql.database') !== 'itrike_test') {
    fwrite(STDERR, "Refusing to run outside the itrike_test database.\n");
    exit(2);
}

config(['filesystems.disks.private_vault.root' => getenv('QUEUE_TEST_VAULT')]);

// Start together so the joins really overlap.
while (microtime(true) < (float) $startAt) {
    usleep(1000);
}

try {
    $terminal = Terminal::findOrFail($terminalId);
    $entry = app(TerminalQueueService::class)->joinQueue(
        User::findOrFail($driverId),
        $terminalId,
        new Point($terminal->location->latitude, $terminal->location->longitude, 4326),
        false,
        $selfiePath,
    );
    echo json_encode(['ok' => true, 'position' => $entry->queue_position]), PHP_EOL;
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => class_basename($e).': '.$e->getMessage()]), PHP_EOL;
}
