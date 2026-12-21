<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\RatingFeedback;
use App\Models\User;
use App\Services\ActivityLoggerService;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The rider app's Account tab: how passengers rated the driver, and what they earned.
 * Passengers stay anonymous here: no names, only the stars, comment and date.
 */
class DriverInsightsController extends Controller
{
    /** GET /driver/ratings: average, star breakdown and the latest comments. */
    public function ratings(Request $request): JsonResponse
    {
        $driverId = $request->user()->id;
        $counts = RatingFeedback::where('driver_id', $driverId)
            ->selectRaw('rating, COUNT(*) AS total')->groupBy('rating')->pluck('total', 'rating');
        $total = (int) $counts->sum();
        $sum = $counts->reduce(fn ($carry, $n, $stars) => $carry + $n * $stars, 0);

        $recent = RatingFeedback::where('driver_id', $driverId)->latest()->limit(30)->get(['rating', 'feedback_text', 'created_at']);

        return response()->json([
            'average' => $total ? round($sum / $total, 2) : null,
            'total' => $total,
            'breakdown' => collect([5, 4, 3, 2, 1])->mapWithKeys(fn ($s) => [(string) $s => (int) ($counts[$s] ?? 0)]),
            'recent' => $recent->map(fn ($r) => [
                'rating' => (int) $r->rating,
                'comment' => filled($r->feedback_text) ? $r->feedback_text : null,
                'created_at' => $r->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * GET /driver/earnings?days=7|30: per day, the passengers dropped off, fares collected,
     * commission taken from the wallet, bonuses earned and what the driver kept. Days are
     * Philippine days.
     */
    public function earnings(Request $request): JsonResponse
    {
        $days = in_array((int) $request->query('days'), [7, 30], true) ? (int) $request->query('days') : 7;
        $to = CarbonImmutable::today();
        $from = $to->subDays($days - 1);
        $totals = $this->totals($request->user()->id, $from, $to, 'DATE(%s)');

        $rows = collect(CarbonPeriod::create($from, $to))->map(fn ($d) => ['day' => $d->format('Y-m-d')] + $this->row($totals, $d->format('Y-m-d')))
            ->reverse()->values();

        return response()->json([
            'days' => $days,
            'totals' => $this->sum($rows),
            'by_day' => $rows,
        ]);
    }

    /** GET /driver/earnings/year?year=2026: month by month, for the yearly summary. */
    public function year(Request $request): JsonResponse
    {
        return response()->json($this->yearSummary($request->user(), $this->yearParam($request)));
    }

    /**
     * POST /driver/earnings/year/link {year}: a link valid for 30 minutes to the printable summary
     * (or ?format=csv), which the app opens in the phone's browser to save or print.
     */
    public function yearLink(Request $request, ActivityLoggerService $logger): JsonResponse
    {
        $year = $this->yearParam($request);
        $params = ['driver' => $request->user()->id, 'year' => $year];
        $logger->log('earnings_summary_downloaded', $request->user(), null, ['year' => $year]);

        return response()->json([
            'year' => $year,
            'url' => URL::temporarySignedRoute('earnings.summary', now()->addMinutes(30), $params),
            'csv_url' => URL::temporarySignedRoute('earnings.summary', now()->addMinutes(30), $params + ['format' => 'csv']),
            'expires_in' => 1800,
        ]);
    }

    /** GET /earnings-summary/{driver}/{year} (signed): the printable page, or a CSV. */
    public function summaryPage(Request $request, User $driver, int $year): View|StreamedResponse
    {
        abort_unless($driver->hasRole('DRIVER') && $year >= 2024 && $year <= (int) now()->year, 404);
        $summary = $this->yearSummary($driver, $year);

        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($summary) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Month', 'Passengers', 'Fares (PHP)', 'Commission (PHP)', 'Bonuses (PHP)', 'Kept (PHP)']);
                foreach ($summary['by_month'] as $m) {
                    fputcsv($out, [$m['month'], $m['passengers'], $m['fares'], $m['commission'], $m['bonus'], $m['kept']]);
                }
                $t = $summary['totals'];
                fputcsv($out, ['Total', $t['passengers'], $t['fares'], $t['commission'], $t['bonus'], $t['kept']]);
                fclose($out);
            }, "ipasada-earnings-{$year}.csv", ['Content-Type' => 'text/csv']);
        }

        return view('earnings.summary', [
            'summary' => $summary,
            'driver' => $driver->loadMissing('vehicles', 'todaMemberships.toda'),
            'csvUrl' => URL::temporarySignedRoute('earnings.summary', now()->addMinutes(30), ['driver' => $driver->id, 'year' => $year, 'format' => 'csv']),
        ]);
    }

    /** @return array{year: int, totals: array, by_month: Collection} */
    private function yearSummary(User $driver, int $year): array
    {
        $from = CarbonImmutable::create($year, 1, 1);
        $to = $from->endOfYear();
        $totals = $this->totals($driver->id, $from, $to, "DATE_FORMAT(%s, '%%Y-%%m')");
        $rows = collect(range(1, 12))->map(fn ($m) => $from->month($m))
            ->filter(fn ($d) => $d->lte(CarbonImmutable::today()))
            ->map(fn ($d) => ['month' => $d->format('Y-m'), 'label' => $d->format('F')] + $this->row($totals, $d->format('Y-m')))->values();

        return ['year' => $year, 'generated_at' => now()->toIso8601String(), 'totals' => $this->sum($rows), 'by_month' => $rows];
    }

    /**
     * Fares, passengers, commission and bonuses grouped by $group (a SQL date format with %s for
     * the column), keyed by the group value.
     *
     * @return array{rides: Collection, commission: Collection, bonus: Collection}
     */
    private function totals(string $driverId, CarbonImmutable $from, CarbonImmutable $to, string $group): array
    {
        $between = [$from->startOfDay(), $to->endOfDay()];
        $dropped = sprintf($group, 'COALESCE(bookings.dropped_off_at, bookings.updated_at)');

        return [
            'rides' => DB::table('bookings')
                ->join('trips', 'trips.id', '=', 'bookings.trip_id')
                ->where('trips.driver_id', $driverId)
                ->where('bookings.status', 'COMPLETED')->where('bookings.is_delete', false)->where('trips.is_delete', false)
                ->whereBetween(DB::raw('COALESCE(bookings.dropped_off_at, bookings.updated_at)'), $between)
                ->groupByRaw($dropped)
                ->get([DB::raw("{$dropped} AS k"), DB::raw('COUNT(*) AS passengers'), DB::raw('SUM(bookings.calculated_fare + bookings.reward_discount) AS fares')])
                ->keyBy('k'),
            'commission' => DB::table('commission_records')
                ->where('driver_id', $driverId)->where('is_delete', false)->whereBetween('created_at', $between)
                ->groupByRaw(sprintf($group, 'created_at'))
                ->selectRaw(sprintf($group, 'created_at').' AS k, SUM(commission_amount) AS n')->pluck('n', 'k'),
            // Goals, streaks and boosts, and wallet credit for badges (Phase 42).
            'bonus' => DB::query()->fromSub(DB::table('incentive_awards')
                ->where('driver_id', $driverId)->whereBetween('created_at', $between)
                ->selectRaw(sprintf($group, 'created_at').' AS k, amount AS n')
                ->unionAll(DB::table('user_achievements')
                    ->where('user_id', $driverId)->where('reward_type', 'WALLET')->where('reward_status', 'PAID')->whereBetween('reward_paid_at', $between)
                    ->selectRaw(sprintf($group, 'reward_paid_at').' AS k, reward_amount AS n')), 'b')
                ->groupBy('k')->selectRaw('k, SUM(n) AS n')->pluck('n', 'k'),
        ];
    }

    /** @return array{passengers: int, fares: float, commission: float, bonus: float, kept: float} */
    private function row(array $totals, string $key): array
    {
        $fares = round((float) ($totals['rides'][$key]->fares ?? 0), 2);
        $fee = round((float) ($totals['commission'][$key] ?? 0), 2);
        $bonus = round((float) ($totals['bonus'][$key] ?? 0), 2);

        return ['passengers' => (int) ($totals['rides'][$key]->passengers ?? 0), 'fares' => $fares, 'commission' => $fee, 'bonus' => $bonus, 'kept' => round($fares - $fee + $bonus, 2)];
    }

    private function sum(Collection $rows): array
    {
        return [
            'passengers' => $rows->sum('passengers'),
            'fares' => round($rows->sum('fares'), 2),
            'commission' => round($rows->sum('commission'), 2),
            'bonus' => round($rows->sum('bonus'), 2),
            'kept' => round($rows->sum('kept'), 2),
        ];
    }

    private function yearParam(Request $request): int
    {
        $data = $request->validate(['year' => ['nullable', 'integer', 'min:2024', 'max:'.now()->year]]);

        return (int) ($data['year'] ?? now()->year);
    }
}
