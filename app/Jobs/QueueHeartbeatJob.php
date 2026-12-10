<?php

namespace App\Jobs;

use App\Services\SystemHealthService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Phase 32.5: the scheduler queues this every minute; a queue worker running it proves the
 * workers are alive. If the stamp goes stale, the workers have stopped (or fallen far behind).
 */
class QueueHeartbeatJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        SystemHealthService::queueBeat();
    }
}
