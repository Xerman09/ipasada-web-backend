<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\RatingFeedback;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
     * commission taken from the wallet and what the driver kept. Days are Philippine days.
     */
    public function earnings(Request $request): JsonResponse
    {
        $days = in_array((int) $request->query('days'), [7, 30], true) ? (int) $request->query('days') : 7;
        $to = CarbonImmutable::today();
        $from = $to->subDays($days - 1);
        $driverId = $request->user()->id;
        $day = 'DATE(COALESCE(bookings.dropped_off_at, bookings.updated_at))';

        $rides = DB::table('bookings')
            ->join('trips', 'trips.id', '=', 'bookings.trip_id')
            ->where('trips.driver_id', $driverId)
            ->where('bookings.status', 'COMPLETED')->where('bookings.is_delete', false)->where('trips.is_delete', false)
            ->whereRaw("{$day} BETWEEN ? AND ?", [$from->toDateString(), $to->toDateString()])
            ->groupByRaw($day)
            ->get([DB::raw("{$day} AS day"), DB::raw('COUNT(*) AS passengers'), DB::raw('SUM(bookings.calculated_fare) AS fares')])
            ->keyBy('day');

        $commission = DB::table('commission_records')
            ->where('driver_id', $driverId)->where('is_delete', false)
            ->whereRaw('DATE(created_at) BETWEEN ? AND ?', [$from->toDateString(), $to->toDateString()])
            ->groupByRaw('DATE(created_at)')
            ->get([DB::raw('DATE(created_at) AS day'), DB::raw('SUM(commission_amount) AS commission')])
            ->keyBy('day');

        $rows = collect(CarbonPeriod::create($from, $to))->map(function ($d) use ($rides, $commission) {
            $key = $d->format('Y-m-d');
            $fares = round((float) ($rides[$key]->fares ?? 0), 2);
            $fee = round((float) ($commission[$key]->commission ?? 0), 2);

            return ['day' => $key, 'passengers' => (int) ($rides[$key]->passengers ?? 0), 'fares' => $fares, 'commission' => $fee, 'kept' => round($fares - $fee, 2)];
        })->reverse()->values();

        return response()->json([
            'days' => $days,
            'totals' => [
                'passengers' => $rows->sum('passengers'),
                'fares' => round($rows->sum('fares'), 2),
                'commission' => round($rows->sum('commission'), 2),
                'kept' => round($rows->sum('kept'), 2),
            ],
            'by_day' => $rows,
        ]);
    }
}
