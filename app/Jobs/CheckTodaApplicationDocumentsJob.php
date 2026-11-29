<?php

namespace App\Jobs;

use App\Models\TodaApplication;
use App\Services\TodaDocumentCheckService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Runs the AI document check after a TODA application is sent, off the web request. */
class CheckTodaApplicationDocumentsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Submitting a batch is quick; a direct call (batching off) can take a minute or two. */
    public int $timeout = 300;

    public int $tries = 1;

    public function __construct(public TodaApplication $application) {}

    public function handle(TodaDocumentCheckService $checks): void
    {
        if ($this->application->isPending()) {
            $checks->runQueued($this->application);
        }
    }
}
