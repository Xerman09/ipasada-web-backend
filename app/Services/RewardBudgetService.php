<?php

namespace App\Services;

use App\Models\SystemConfiguration;
use App\Models\Town;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Phase 38.4: monthly limits on what iPasada pays for.
 *  - DISCOUNTS: passenger discounts (vouchers and points) iPasada pays the driver for at drop-off.
 *  - BONUSES: driver bonuses iPasada funds (TODA-funded ones are the TODA's own money).
 *
 * Each has a system budget (REWARD_MONTHLY_BUDGET, BONUS_MONTHLY_BUDGET) on all towns' spending
 * and an optional town budget on that town's own. 0 or empty means no limit. When one is reached,
 * new promo claims, referral gifts, points earned and iPasada bonuses stop until the 1st; vouchers
 * and points passengers already hold still work, so spending can pass the budget by what is
 * already held. The operator is emailed at 80% and at 100%, once a month for each budget.
 */
class RewardBudgetService
{
    public const KINDS = [
        'DISCOUNTS' => ['key' => 'REWARD_MONTHLY_BUDGET', 'label' => 'passenger discounts'],
        'BONUSES' => ['key' => 'BONUS_MONTHLY_BUDGET', 'label' => 'iPasada driver bonuses'],
    ];

    /** The system budget, or a town's own (null when the town has none). 0: no limit. */
    public static function budget(string $kind, ?string $town = null): int
    {
        $key = self::KINDS[$kind]['key'];
        $v = $town ? Town::setting($town, $key) : SystemConfiguration::where('key', $key)->value('value');

        return is_numeric($v) ? max(0, (int) $v) : 0;
    }

    /** What iPasada paid this month (Philippine time), in all towns or in one. */
    public static function spent(string $kind, ?string $town = null, ?Carbon $at = null): float
    {
        // Dates are stored in the app's timezone; the month is the Philippine month.
        $start = ($at ?? now())->copy()->timezone('Asia/Manila')->startOfMonth();
        $from = $start->copy()->timezone(config('app.timezone'));
        $to = $start->copy()->addMonth()->timezone(config('app.timezone'));
        $query = $kind === 'DISCOUNTS'
            ? DB::table('bookings as x')->where('x.status', 'COMPLETED')->whereBetween('x.dropped_off_at', [$from, $to])->where('x.reward_discount', '>', 0)
                ->selectRaw('COALESCE(SUM(x.reward_discount), 0) AS total')
            : DB::table('incentive_awards as x')->where('x.funded_by', 'IPASADA')->whereBetween('x.created_at', [$from, $to])
                ->selectRaw('COALESCE(SUM(x.amount), 0) AS total');
        if ($town) {
            $query->join('todas as t', 't.id', '=', 'x.toda_id')->where('t.lgu_municipality', $town);
        }

        $total = (float) $query->value('total');
        if ($kind === 'BONUSES') {
            // Phase 42: wallet credit for driver badges comes out of the same budget.
            $badges = DB::table('user_achievements as x')->where('x.reward_type', 'WALLET')->where('x.reward_status', 'PAID')->whereBetween('x.reward_paid_at', [$from, $to]);
            if ($town) {
                $badges->join('todas as t', 't.id', '=', 'x.toda_id')->where('t.lgu_municipality', $town);
            }
            $total += (float) $badges->sum('x.reward_amount');
        }

        return round($total, 2);
    }

    /** Whether new rewards of this kind are stopped in the town (system or town budget used up). */
    public function reached(string $kind, ?string $town): bool
    {
        foreach ($this->scopes($town) as $scope) {
            $budget = self::budget($kind, $scope);
            if ($budget > 0 && self::spent($kind, $scope) >= $budget) {
                return true;
            }
        }

        return false;
    }

    /**
     * Called after iPasada pays a discount or a bonus: emails the operator the first time this
     * month a budget passes 80% or 100%.
     */
    public function afterSpend(string $kind, ?string $town): void
    {
        foreach ($this->scopes($town) as $scope) {
            $budget = self::budget($kind, $scope);
            if ($budget <= 0) {
                continue;
            }
            $spent = self::spent($kind, $scope);
            $level = $spent >= $budget ? 100 : ($spent >= 0.8 * $budget ? 80 : 0);
            if ($level === 0) {
                continue;
            }
            $month = now()->timezone('Asia/Manila')->format('Y-m');
            $where = $scope ? "in {$scope}" : 'across all towns';
            // add() is atomic: only the first crossing this month sends.
            if (! Cache::add("reward-budget:{$kind}:".($scope ?? 'ALL').":{$month}:{$level}", true, now()->addDays(40))) {
                continue;
            }
            $label = self::KINDS[$kind]['label'];
            $peso = fn (float $v) => '₱'.number_format($v, 2);
            app(ActivityLoggerService::class)->log('reward_budget_'.$level, null, null, ['kind' => $kind, 'town' => $scope, 'spent' => $spent, 'budget' => $budget]);
            AlertService::problem("reward-budget-{$kind}-".($scope ?? 'all')."-{$month}-{$level}",
                $level === 100 ? "Monthly budget for {$label} reached {$where}" : "80% of the monthly budget for {$label} used {$where}",
                "{$peso($spent)} of the {$peso((float) $budget)} monthly budget for {$label} {$where} is used this month.\n\n"
                .($level === 100
                    ? ($kind === 'DISCOUNTS'
                        ? 'New promo claims, referral gifts and reward points are stopped until the 1st. Vouchers and points passengers already have still work.'
                        : 'New iPasada-funded driver bonuses are stopped until the 1st. TODA-funded bonuses go on.')
                    : 'New rewards stop when it reaches 100%.')
                ."\n\nChange the budget in Configuration (".self::KINDS[$kind]['key'].') or on the town’s page.');
        }
    }

    /** @return list<?string> the system (null) and, when known, the town */
    private function scopes(?string $town): array
    {
        return $town ? [null, $town] : [null];
    }
}
