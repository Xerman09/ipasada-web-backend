<?php

namespace App\Console\Commands;

use App\Services\Payments\PaymentMatchService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** Phase 33.6: matches a day's gateway payments with rides and top-ups (yesterday by default). */
class MatchPayments extends Command
{
    protected $signature = 'itrike:payments:match {--date= : The day to match, YYYY-MM-DD (default yesterday)}';

    protected $description = 'Match GCash and Maya payments at the gateway with rides and top-ups';

    public function handle(PaymentMatchService $match): int
    {
        $day = $this->option('date') ? Carbon::parse((string) $this->option('date')) : now()->subDay();
        $result = $match->matchDay($day->startOfDay());
        $this->info("{$result['matched']} matched, ".count($result['issues']).' to review.');
        foreach ($result['issues'] as $i) {
            $this->line("  {$i['issue']}  {$i['gateway']}  {$i['ref']}");
        }

        return self::SUCCESS;
    }
}
