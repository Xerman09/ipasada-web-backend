<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\SystemActivityLog;
use App\Services\ActivityLoggerService;
use App\Services\BackupService;
use App\Services\DispatchStatsService;
use App\Services\GoLiveChecklist;
use App\Services\SystemHealthService;
use App\Support\TownScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/** System health: is the scheduler running, are jobs failing, are texts and payment webhooks getting through. */
class SystemHealthController extends Controller
{
    public function __construct(private SystemHealthService $health) {}

    public function index(Request $request, GoLiveChecklist $checklist, BackupService $backups, DispatchStatsService $dispatch): View
    {
        // Phase 32.3: dispatch numbers, only for the towns this admin covers.
        $towns = TownScope::towns($request->user());
        $town = TownScope::names($request->user())->contains($request->query('town')) ? (string) $request->query('town') : null;

        return view('admin.health.index', [
            'dispatchTotals' => $dispatch->totals($towns),
            'dispatchCompare' => $dispatch->comparison($towns),
            'dispatchByTown' => $dispatch->byTown($towns),
            'dispatchByHour' => $dispatch->byHour($towns, $town),
            'dispatchTown' => $town,
            'dispatchTowns' => TownScope::names($request->user()),
            'dispatchDays' => DispatchStatsService::DAYS,
            'checklist' => collect($checklist->items())->groupBy('group'),
            'backups' => collect(rescue(fn () => $backups->list(), [], false))->take(6),
            'lastBackup' => $checklist->lastBackup(),
            'restoreCheck' => SystemActivityLog::whereIn('action', ['backup_restore_checked', 'backup_restore_check_failed'])->latest()->first(),
            'scheduler' => $this->health->scheduler(),
            'services' => $this->health->services(),
            'worker' => $this->health->queueWorker(),
            'reverb' => $this->health->reverb(),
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
