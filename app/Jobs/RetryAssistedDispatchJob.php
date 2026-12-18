<?php

namespace App\Jobs;

use App\Models\Booking;
use App\Services\DispatchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Phase 36.3: a wheelchair ride waiting for a driver tagged for it looks at the line again every
 * 30 seconds. A tagged driver who joined gets the offer; once the wait is over, the first in line
 * does. Safe to run twice: it only acts on a PENDING booking with no open offer, and the offer
 * sweep catches a booking whose job was lost. A job run before it is due (a queue that ignores
 * delays) does nothing, so it cannot loop; the sweep then picks the booking up.
 */
class RetryAssistedDispatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public string $bookingId, public ?string $terminalId, public int $dueAt) {}

    /** Queued to run ASSIST_RETRY_SECONDS from now. */
    public static function later(string $bookingId, ?string $terminalId): void
    {
        $due = now()->addSeconds(DispatchService::ASSIST_RETRY_SECONDS);
        self::dispatch($bookingId, $terminalId, $due->getTimestamp())->delay($due);
    }

    public function handle(DispatchService $dispatch): void
    {
        if (now()->getTimestamp() < $this->dueAt) {
            return;
        }
        if ($booking = Booking::find($this->bookingId)) {
            $dispatch->retryWaiting($booking, $this->terminalId);
        }
    }
}
