<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Services\ActivityLoggerService;
use App\Services\SystemHealthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/** System health: is the scheduler running, are jobs failing, are texts and payment webhooks getting through. */
class SystemHealthController extends Controller
{
    public function __construct(private SystemHealthService $health) {}

    public function index(): View
    {
        return view('admin.health.index', [
            'scheduler' => $this->health->scheduler(),
            'services' => $this->health->services(),
            'queue' => $this->health->queue(),
            'failedJobs' => $this->health->failedJobs(),
            'failedJobCount' => $this->health->failedJobCount(),
            'sms' => $this->health->events('sms_failed'),
            'webhooks' => $this->health->events('payment_webhook_rejected'),
            'credits' => $this->health->smsCredits(),
            'days' => SystemHealthService::WINDOW_DAYS,
        ]);
    }

    public function retryJob(string $uuid, ActivityLoggerService $logger): RedirectResponse
    {
        Artisan::call('queue:retry', ['id' => [$uuid]]);
        $logger->log('failed_job_retried', null, null, ['uuid' => $uuid]);

        return back()->with('status', 'Job sent back to the queue.');
    }

    public function forgetJob(string $uuid, ActivityLoggerService $logger): RedirectResponse
    {
        Artisan::call('queue:forget', ['id' => $uuid]);
        $logger->log('failed_job_forgotten', null, null, ['uuid' => $uuid]);

        return back()->with('status', 'Failed job removed.');
    }

    public function refreshCredits(): RedirectResponse
    {
        Cache::forget('health:sms-credits');

        return back();
    }
}
