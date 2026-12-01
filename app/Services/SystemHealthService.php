<?php

namespace App\Services;

use App\Models\SystemActivityLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

/**
 * What the System health page shows: the scheduler heartbeat, the background job queue and failed
 * jobs, texts that did not go out, payment webhooks the server turned away, and SMS credits left.
 * Every check is wrapped so one broken service never breaks the page.
 */
class SystemHealthService
{
    public const HEARTBEAT_KEY = 'health:scheduler:last-run';

    /** Minutes without a scheduler run before it is shown as down. */
    public const SCHEDULER_STALE_MINUTES = 3;

    public const WINDOW_DAYS = 7;

    /** Menu badge: the scheduler is down, plus failed jobs. Cheap; never throws. */
    public static function alertCount(): int
    {
        return (int) rescue(fn () => (app(self::class)->scheduler()['ok'] ? 0 : 1) + app(self::class)->failedJobCount(), 0, false);
    }

    public static function beat(): void
    {
        Cache::put(self::HEARTBEAT_KEY, now()->toIso8601String(), now()->addDay());
    }

    public function scheduler(): array
    {
        $last = rescue(fn () => Cache::get(self::HEARTBEAT_KEY), null, false);
        $at = $last ? Carbon::parse($last) : null;

        return ['last_run' => $at, 'ok' => $at && $at->gt(now()->subMinutes(self::SCHEDULER_STALE_MINUTES))];
    }

    public function services(): array
    {
        return [
            'Database' => rescue(fn () => (bool) DB::select('select 1'), false, false),
            'Redis' => rescue(fn () => (bool) Redis::ping(), false, false),
        ];
    }

    /** Jobs waiting, scheduled for later, running, and running for too long (stuck). */
    public function queue(): array
    {
        $name = (string) config('queue.connections.redis.queue', 'default');
        $retryAfter = (int) config('queue.connections.redis.retry_after', 90);

        return rescue(function () use ($name, $retryAfter) {
            $connection = Redis::connection(config('queue.connections.redis.connection', 'default'));

            return [
                'driver' => config('queue.default'),
                'waiting' => (int) $connection->llen("queues:{$name}"),
                'delayed' => (int) $connection->zcard("queues:{$name}:delayed"),
                'running' => (int) $connection->zcard("queues:{$name}:reserved"),
                // Reserved jobs whose time is up: the worker died or the job hangs.
                'stuck' => (int) $connection->zcount("queues:{$name}:reserved", '-inf', (string) (now()->timestamp - $retryAfter)),
            ];
        }, ['driver' => config('queue.default'), 'waiting' => null, 'delayed' => null, 'running' => null, 'stuck' => null], false);
    }

    public function failedJobs(int $limit = 15)
    {
        return rescue(fn () => DB::table('failed_jobs')->orderByDesc('failed_at')->limit($limit)->get()->map(fn ($j) => [
            'uuid' => $j->uuid,
            'job' => class_basename(json_decode($j->payload, true)['displayName'] ?? 'Job'),
            'queue' => $j->queue,
            'error' => mb_strimwidth(strtok((string) $j->exception, "\n"), 0, 220, '…'),
            'failed_at' => Carbon::parse($j->failed_at),
        ]), collect(), false);
    }

    public function failedJobCount(): int
    {
        return (int) rescue(fn () => DB::table('failed_jobs')->count(), 0, false);
    }

    /** Recent audit-log events of one kind (failed texts, rejected webhooks). */
    public function events(string $action, int $limit = 10): array
    {
        $since = now()->subDays(self::WINDOW_DAYS);

        return [
            'count' => SystemActivityLog::where('action', $action)->where('created_at', '>=', $since)->count(),
            'recent' => SystemActivityLog::where('action', $action)->latest()->limit($limit)->get(['new_values', 'created_at']),
        ];
    }

    /** SMS credits left at Semaphore, cached for 10 minutes. */
    public function smsCredits(): array
    {
        $key = config('services.semaphore.key');
        if (! $key) {
            return ['configured' => false, 'credits' => null];
        }

        return Cache::remember('health:sms-credits', now()->addMinutes(10), function () use ($key) {
            $credits = rescue(function () use ($key) {
                $r = Http::timeout(8)->get('https://api.semaphore.co/api/v4/account', ['apikey' => $key]);

                return $r->successful() ? (float) ($r->json('credit_balance') ?? $r->json('0.credit_balance')) : null;
            }, null, false);

            return ['configured' => true, 'credits' => $credits];
        });
    }
}
