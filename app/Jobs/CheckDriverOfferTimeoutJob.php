<?php

namespace App\Jobs;

use App\Models\DispatchLog;
use App\Services\DispatchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Task 6.2: queued with a 20-second delay when an offer is sent. If the driver has not
 * answered by then, the offer is marked TIMEOUT, the driver goes to the back of the line
 * and the next waiting driver gets the offer.
 *
 * Safe to run early or twice: it only acts on an unanswered offer that has expired. A
 * scheduled sweep (every 10 seconds) catches offers whose job was lost or ran early.
 */
class CheckDriverOfferTimeoutJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public string $offerId) {}

    public function handle(DispatchService $dispatch): void
    {
        $offer = DispatchLog::find($this->offerId);

        if ($offer && $offer->outcome === null && $dispatch->offerHasExpired($offer)) {
            $dispatch->expireOffer($offer, 'TIMEOUT');
        }
    }
}
