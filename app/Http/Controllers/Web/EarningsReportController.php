<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Toda;
use App\Services\ActivityLoggerService;
use App\Support\TownScope;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Earnings: completed rides, fares, discounts, iPasada's commission and wallet top-ups per day,
 * for a date range. Admins see every TODA (and a per-TODA split); a TODA president sees their own.
 * Days are Philippine days (the app timezone). Download the daily rows as CSV.
 */
class EarningsReportController extends Controller
{
    /** At most a year per report, to keep the queries quick. */
    public const MAX_DAYS = 366;

    public function index(Request $request): View|StreamedResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $f = $this->filters($request, $isAdmin ? null : $user->toda_id);

        $rides = $this->rides($f);
        $commission = $this->commission($f);
        $topups = $this->topups($f);

        $days = collect(CarbonPeriod::create($f['from'], $f['to']))->map(function ($d) use ($rides, $commission, $topups) {
            $day = $d->format('Y-m-d');
            $r = $rides->where('day', $day);
            $t = $topups->where('day', $day);

            return [
                'day' => $day,
                'rides' => (int) $r->sum('rides'),
                'fares' => round((float) $r->sum('fares'), 2),
                'discounts' => round((float) $r->sum('discounts'), 2),
                'commission' => round((float) $commission->where('day', $day)->sum('commission'), 2),
                'topups' => round((float) $t->sum('amount'), 2),
            ];
        })->reverse()->values();

        if ($request->query('format') === 'csv') {
            app(ActivityLoggerService::class)->log('earnings_exported', null, null, ['from' => $f['from'], 'to' => $f['to'], 'toda_id' => $f['toda']]);

            return $this->csv($days, $f);
        }

        $todaNames = TownScope::whereTown(Toda::query(), $user)->pluck('code', 'id');
        $byToda = $isAdmin && ! $f['toda']
            ? $todaNames->map(fn ($code, $id) => [
                'code' => $code,
                'rides' => (int) $rides->where('toda_id', $id)->sum('rides'),
                'fares' => (float) $rides->where('toda_id', $id)->sum('fares'),
                'discounts' => (float) $rides->where('toda_id', $id)->sum('discounts'),
                'commission' => (float) $commission->where('toda_id', $id)->sum('commission'),
                'topups' => (float) $topups->where('toda_id', $id)->sum('amount'),
            ])->filter(fn ($row) => $row['rides'] > 0 || $row['commission'] > 0 || $row['topups'] > 0)->sortByDesc('fares')->values()
            : collect();

        return view('earnings.index', [
            'isAdmin' => $isAdmin,
            'filters' => $f,
            'days' => $days,
            'totals' => [
                'rides' => $days->sum('rides'),
                'fares' => $days->sum('fares'),
                'discounts' => $days->sum('discounts'),
                'commission' => $days->sum('commission'),
                'topups' => $days->sum('topups'),
            ],
            'topupSources' => $topups->groupBy('source')->map(fn ($rows) => (float) $rows->sum('amount')),
            'byToda' => $byToda,
            'todas' => $isAdmin ? TownScope::whereTown(Toda::query(), $user)->orderBy('name')->get(['id', 'name', 'code']) : collect(),
            'route' => $isAdmin ? 'admin.earnings.index' : 'toda.earnings.index',
        ]);
    }

    /** Completed bookings, by drop-off day and TODA. */
    private function rides(array $f): Collection
    {
        $day = 'DATE(COALESCE(bookings.dropped_off_at, bookings.updated_at))';

        return DB::table('bookings')
            ->join('trips', 'trips.id', '=', 'bookings.trip_id')
            ->where('bookings.status', 'COMPLETED')->where('bookings.is_delete', false)->where('trips.is_delete', false)
            ->whereRaw("{$day} BETWEEN ? AND ?", [$f['from'], $f['to']])
            ->when($f['toda'] ?? $f['todas'], fn ($q, $toda) => $q->whereIn('trips.toda_id', (array) $toda))
            ->groupByRaw("{$day}, trips.toda_id")
            ->get([DB::raw("{$day} AS day"), 'trips.toda_id', DB::raw('COUNT(*) AS rides'), DB::raw('SUM(bookings.calculated_fare) AS fares'), DB::raw('SUM(bookings.discount_amount_applied) AS discounts')]);
    }

    /** Commission charged to drivers' wallets, by day and TODA. */
    private function commission(array $f): Collection
    {
        return DB::table('commission_records')
            ->join('trips', 'trips.id', '=', 'commission_records.trip_id')
            ->where('commission_records.is_delete', false)
            ->whereRaw('DATE(commission_records.created_at) BETWEEN ? AND ?', [$f['from'], $f['to']])
            ->when($f['toda'] ?? $f['todas'], fn ($q, $toda) => $q->whereIn('trips.toda_id', (array) $toda))
            ->groupByRaw('DATE(commission_records.created_at), trips.toda_id')
            ->get([DB::raw('DATE(commission_records.created_at) AS day'), 'trips.toda_id', DB::raw('SUM(commission_records.commission_amount) AS commission')]);
    }

    /** Wallet top-ups (GCash, Maya, cash at the TODA), by day, source and the driver's current TODA. */
    private function topups(array $f): Collection
    {
        return DB::table('wallet_transactions')
            ->join('driver_wallets', 'driver_wallets.id', '=', 'wallet_transactions.wallet_id')
            ->leftJoin('driver_toda_memberships as m', fn ($j) => $j->on('m.driver_id', '=', 'driver_wallets.driver_id')->where('m.is_active', true))
            ->where('wallet_transactions.type', 'TOP_UP')
            ->whereRaw('DATE(wallet_transactions.created_at) BETWEEN ? AND ?', [$f['from'], $f['to']])
            ->when($f['toda'] ?? $f['todas'], fn ($q, $toda) => $q->whereIn('m.toda_id', (array) $toda))
            ->groupByRaw('DATE(wallet_transactions.created_at), m.toda_id, wallet_transactions.source')
            ->get([DB::raw('DATE(wallet_transactions.created_at) AS day'), 'm.toda_id', 'wallet_transactions.source', DB::raw('SUM(wallet_transactions.amount) AS amount')]);
    }

    /** @return array{from: string, to: string, toda: ?string} */
    private function filters(Request $request, ?string $presidentToda): array
    {
        $date = function (?string $value, CarbonImmutable $default): CarbonImmutable {
            try {
                return $value ? CarbonImmutable::createFromFormat('Y-m-d', $value)->startOfDay() : $default;
            } catch (\Throwable) {
                return $default;
            }
        };
        $to = $date($request->query('to'), CarbonImmutable::today());
        $from = $date($request->query('from'), $to->startOfMonth());
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) >= self::MAX_DAYS) {
            $from = $to->subDays(self::MAX_DAYS - 1);
        }

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            // A president is always held to their own TODA, whatever the URL says.
            'toda' => $presidentToda ?? TownScope::pickToda($request->user(), $request->query('toda')),
            // An admin with towns assigned only counts their towns' TODAs.
            'todas' => $presidentToda ? null : TownScope::todaFilter($request->user()),
        ];
    }

    private function csv(Collection $days, array $f): StreamedResponse
    {
        $code = $f['toda'] ? Toda::whereKey($f['toda'])->value('code') : 'all-todas';
        $name = "ipasada-earnings-{$code}-{$f['from']}-to-{$f['to']}.csv";

        return response()->streamDownload(function () use ($days) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date', 'Completed rides', 'Fares (PHP)', 'Discounts given (PHP)', 'Commission (PHP)', 'Drivers kept (PHP)', 'Wallet top-ups (PHP)']);
            foreach ($days->reverse() as $d) {
                fputcsv($out, [$d['day'], $d['rides'], number_format($d['fares'], 2, '.', ''), number_format($d['discounts'], 2, '.', ''),
                    number_format($d['commission'], 2, '.', ''), number_format($d['fares'] - $d['commission'], 2, '.', ''), number_format($d['topups'], 2, '.', '')]);
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
