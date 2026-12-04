<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Toda;
use App\Services\ActivityLoggerService;
use App\Support\TownScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Demand and service reports: when people book (hour × weekday), where (busiest pickup spots),
 * how well each TODA serves them (completion, cancellations, missed pickups, pickup wait) and how
 * busy drivers are (online hours vs time on trips). Admins see every TODA and can filter; a TODA
 * president sees their own. Tables download as CSV for LGU reporting.
 */
class ServiceReportController extends Controller
{
    public const MAX_DAYS = 366;

    public function index(Request $request): View|StreamedResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $f = $this->filters($request, $isAdmin ? null : $user->toda_id);

        $service = $this->serviceByToda($f);
        $drivers = $this->driverActivity($f);

        if ($request->query('format') === 'csv') {
            app(ActivityLoggerService::class)->log('service_report_exported', null, null, ['table' => $request->query('table'), 'from' => $f['from'], 'to' => $f['to'], 'toda_id' => $f['toda']]);

            return $request->query('table') === 'drivers' ? $this->driversCsv($drivers, $f) : $this->serviceCsv($service, $f);
        }

        return view('reports.service', [
            'isAdmin' => $isAdmin,
            'filters' => $f,
            'route' => $isAdmin ? 'admin.reports.service' : 'toda.reports.service',
            'todas' => $isAdmin ? TownScope::whereTown(Toda::query(), $user)->orderBy('name')->get(['id', 'name', 'code']) : collect(),
            'heat' => $this->demandByHour($f),
            'spots' => $this->busiestSpots($f),
            'service' => $service,
            'unassigned' => ($f['toda'] ?? $f['todas']) ? null : $this->bookings($f)->whereNull('bookings.trip_id')->count(),
            'drivers' => $drivers,
            'trackingSince' => DB::table('driver_activity_days')->min('day'),
        ]);
    }

    /** Bookings in the date range, limited to the TODA (through the trip) when one is chosen. */
    private function bookings(array $f): Builder
    {
        return DB::table('bookings')
            ->where('bookings.is_delete', false)
            ->whereBetween('bookings.created_at', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['toda'] ?? $f['todas'], fn ($q, $toda) => $q->join('trips as ft', 'ft.id', '=', 'bookings.trip_id')->whereIn('ft.toda_id', (array) $toda));
    }

    /** @return array<int, array<int, int>> [weekday 1=Mon..7=Sun][hour 0..23] => bookings */
    private function demandByHour(array $f): array
    {
        $grid = array_fill(1, 7, array_fill(0, 24, 0));
        // WEEKDAY(): 0 = Monday.
        $this->bookings($f)
            ->selectRaw('WEEKDAY(bookings.created_at) + 1 AS wd, HOUR(bookings.created_at) AS hr, COUNT(*) AS total')
            ->groupBy('wd', 'hr')
            ->get()->each(function ($r) use (&$grid) {
                $grid[(int) $r->wd][(int) $r->hr] = (int) $r->total;
            });

        return $grid;
    }

    /** The 12 busiest pickup spots, grouped to about 100 m. */
    private function busiestSpots(array $f): Collection
    {
        return $this->bookings($f)
            ->selectRaw('ROUND(ST_Latitude(bookings.pickup_location), 3) AS lat, ROUND(ST_Longitude(bookings.pickup_location), 3) AS lng, COUNT(*) AS total, MAX(bookings.origin_barangay) AS barangay, MAX(bookings.pickup_address) AS address')
            ->groupBy('lat', 'lng')
            ->orderByDesc('total')->limit(12)->get()
            ->map(fn ($r) => ['lat' => (float) $r->lat, 'lng' => (float) $r->lng, 'total' => (int) $r->total, 'label' => $r->address ?: ($r->barangay ?: sprintf('%.3f, %.3f', $r->lat, $r->lng))]);
    }

    /** Per TODA: bookings a driver took, outcomes, and pickup wait (minutes; a walk-up whose driver was already there counts as 0). */
    private function serviceByToda(array $f): Collection
    {
        $todas = Toda::pluck('code', 'id');

        return DB::table('bookings')
            ->join('trips', 'trips.id', '=', 'bookings.trip_id')
            ->where('bookings.is_delete', false)
            ->whereBetween('bookings.created_at', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['toda'] ?? $f['todas'], fn ($q, $toda) => $q->whereIn('trips.toda_id', (array) $toda))
            ->selectRaw("trips.toda_id,
                COUNT(*) AS bookings,
                SUM(bookings.status = 'COMPLETED') AS completed,
                SUM(bookings.status = 'CANCELLED') AS cancelled,
                SUM(bookings.status = 'NO_SHOW') AS no_show,
                AVG(GREATEST(0, TIMESTAMPDIFF(SECOND, bookings.created_at, bookings.driver_arrived_at))) / 60 AS wait_arrive,
                AVG(GREATEST(0, TIMESTAMPDIFF(SECOND, bookings.created_at, bookings.boarded_at))) / 60 AS wait_board,
                AVG(GREATEST(0, TIMESTAMPDIFF(SECOND, bookings.boarded_at, bookings.dropped_off_at))) / 60 AS ride_minutes")
            ->groupBy('trips.toda_id')->get()
            ->map(fn ($r) => [
                'toda' => $todas[$r->toda_id] ?? '—',
                'bookings' => (int) $r->bookings,
                'completed' => (int) $r->completed,
                'cancelled' => (int) $r->cancelled,
                'no_show' => (int) $r->no_show,
                'completion_rate' => $r->bookings ? round($r->completed / $r->bookings * 100) : 0,
                'wait_arrive' => $r->wait_arrive !== null ? round((float) $r->wait_arrive, 1) : null,
                'wait_board' => $r->wait_board !== null ? round((float) $r->wait_board, 1) : null,
                'ride_minutes' => $r->ride_minutes !== null ? round((float) $r->ride_minutes, 1) : null,
            ])->sortByDesc('bookings')->values();
    }

    /** Per driver: online hours (counted since tracking began), trips, passengers and time on trips. */
    private function driverActivity(array $f): Collection
    {
        $online = DB::table('driver_activity_days')->whereBetween('day', [$f['from'], $f['to']])
            ->selectRaw('driver_id, SUM(online_minutes) AS minutes')->groupBy('driver_id')->pluck('minutes', 'driver_id');

        $completedTrips = fn () => DB::table('trips')
            ->where('trips.is_delete', false)->where('trips.status', 'COMPLETED')
            ->whereBetween('trips.completed_at', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['toda'] ?? $f['todas'], fn ($q, $toda) => $q->whereIn('trips.toda_id', (array) $toda));

        $trips = $completedTrips()
            ->selectRaw('trips.driver_id, COUNT(*) AS trips, SUM(TIMESTAMPDIFF(SECOND, trips.started_at, trips.completed_at)) / 60 AS trip_minutes')
            ->groupBy('trips.driver_id')->get()->keyBy('driver_id');
        $passengers = $completedTrips()->join('bookings', 'bookings.trip_id', '=', 'trips.id')->where('bookings.status', 'COMPLETED')
            ->selectRaw('trips.driver_id, COUNT(*) AS total')->groupBy('trips.driver_id')->pluck('total', 'driver_id');

        $ids = collect($online->keys())->merge($trips->keys())->unique();
        if ($f['toda'] ?? $f['todas']) {
            $ids = $ids->intersect(DB::table('driver_toda_memberships')->whereIn('toda_id', (array) ($f['toda'] ?? $f['todas']))->where('is_active', true)->pluck('driver_id'));
        }
        $names = DB::table('users')->whereIn('id', $ids)->pluck('full_name', 'id');

        return $ids->map(function ($id) use ($online, $trips, $passengers, $names) {
            $onlineMin = (int) ($online[$id] ?? 0);
            $tripMin = (int) round((float) ($trips[$id]->trip_minutes ?? 0));

            return [
                'driver' => $names[$id] ?? 'Driver',
                'online_hours' => round($onlineMin / 60, 1),
                'trips' => (int) ($trips[$id]->trips ?? 0),
                'passengers' => (int) ($passengers[$id] ?? 0),
                'trip_hours' => round($tripMin / 60, 1),
                'busy_share' => $onlineMin > 0 ? min(100, (int) round($tripMin / $onlineMin * 100)) : null,
            ];
        })->sortByDesc('trips')->values();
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
        $from = $date($request->query('from'), $to->subDays(29));
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) >= self::MAX_DAYS) {
            $from = $to->subDays(self::MAX_DAYS - 1);
        }

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'toda' => $presidentToda ?? TownScope::pickToda($request->user(), $request->query('toda')),
            // An admin with towns assigned only counts their towns' TODAs.
            'todas' => $presidentToda ? null : TownScope::todaFilter($request->user()),
        ];
    }

    private function serviceCsv(Collection $rows, array $f): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['TODA', 'Bookings with a driver', 'Completed', 'Cancelled', 'Missed pickups', 'Completion %', 'Avg minutes to driver arrival', 'Avg minutes to boarding', 'Avg ride minutes']);
            foreach ($rows as $r) {
                fputcsv($out, [$r['toda'], $r['bookings'], $r['completed'], $r['cancelled'], $r['no_show'], $r['completion_rate'], $r['wait_arrive'], $r['wait_board'], $r['ride_minutes']]);
            }
            fclose($out);
        }, "ipasada-service-{$f['from']}-to-{$f['to']}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function driversCsv(Collection $rows, array $f): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Driver', 'Hours online', 'Trips', 'Passengers', 'Hours on trips', 'Share of online time on trips %']);
            foreach ($rows as $r) {
                fputcsv($out, [$r['driver'], $r['online_hours'], $r['trips'], $r['passengers'], $r['trip_hours'], $r['busy_share']]);
            }
            fclose($out);
        }, "ipasada-driver-activity-{$f['from']}-to-{$f['to']}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
