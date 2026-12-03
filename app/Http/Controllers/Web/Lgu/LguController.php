<?php

namespace App\Http\Controllers\Web\Lgu;

use App\Http\Controllers\Controller;
use App\Models\FareOrdinance;
use App\Services\ActivityLoggerService;
use App\Services\FareOrdinanceService;
use App\Services\LguReportService;
use App\Services\RoadRestrictionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Phase 25: the town's read-only pages (EnsureLguScope picks the town). An LGU account sees
 * every TODA in its municipality: overview, franchise registry, fares against the ordinance,
 * SOS and complaints, the monthly report for the Sangguniang Bayan, and road restrictions.
 */
class LguController extends Controller
{
    public const REGISTRY_STATUSES = [
        'EXPIRED' => 'Expired',
        'EXPIRING' => 'Expiring in 30 days',
        'VALID' => 'Valid',
        'NO_TRICYCLE' => 'No tricycle on file',
    ];

    public function __construct(private LguReportService $reports) {}

    private function town(Request $request): string
    {
        return $request->attributes->get('currentTown');
    }

    public function overview(Request $request): View
    {
        return view('lgu.overview', $this->reports->overview($this->town($request)));
    }

    public function registry(Request $request): View
    {
        $town = $this->town($request);
        $filters = $this->registryFilters($request);
        $all = $this->reports->registry($town, ['toda' => $filters['toda'], 'q' => $filters['q']]);

        return view('lgu.registry', [
            'rows' => $filters['status'] ? $all->where('status', $filters['status'])->values() : $all,
            'counts' => $all->countBy('status'),
            'filters' => $filters,
            'todas' => $this->reports->todas($town),
            'statuses' => self::REGISTRY_STATUSES,
        ]);
    }

    public function registryCsv(Request $request): StreamedResponse
    {
        $town = $this->town($request);
        $rows = $this->reports->registry($town, $this->registryFilters($request));
        app(ActivityLoggerService::class)->log('lgu_registry_exported', null, null, ['town' => $town, 'rows' => $rows->count()]);

        return $this->csv('franchise-registry-'.str($town)->slug().'-'.now()->format('Y-m-d').'.csv',
            ['TODA', 'Body no.', 'Driver', 'Plate', 'MTOP no.', 'Make and model', 'MTOP expires', 'License expires', 'NBI expires', 'Status', 'Driver status'],
            $rows->map(fn ($r) => [$r['toda_code'], $r['body_number'], $r['name'], $r['plate'], $r['mtop'], $r['make_model'], $r['mtop_expires'], $r['license_expires'], $r['nbi_expires'], self::REGISTRY_STATUSES[$r['status']], $r['driver_status']]));
    }

    public function fares(Request $request, FareOrdinanceService $ordinances): View
    {
        $town = $this->town($request);

        return view('lgu.fares', [
            'ordinances' => $ordinances->currentForTown($town),
            'history' => FareOrdinance::where('lgu_municipality', $town)->orderByDesc('effective_from')->limit(20)->get(),
            'matrix' => $ordinances->matrix($town),
            'maxPeak' => $ordinances->maxPeak($town),
        ]);
    }

    public function safety(Request $request): View
    {
        return view('lgu.safety', $this->reports->safety($this->town($request)));
    }

    public function monthly(Request $request): View
    {
        $town = $this->town($request);
        $month = $this->month($request);
        app(ActivityLoggerService::class)->log('lgu_monthly_report_viewed', null, null, ['town' => $town, 'month' => $month->format('Y-m')]);

        return view('lgu.monthly', [
            'report' => $this->reports->monthly($town, $month),
            'month' => $month,
            'months' => collect(range(0, 11))->map(fn ($i) => CarbonImmutable::now()->startOfMonth()->subMonthsNoOverflow($i)),
        ]);
    }

    public function monthlyCsv(Request $request): StreamedResponse
    {
        $town = $this->town($request);
        $month = $this->month($request);
        $r = $this->reports->monthly($town, $month);

        return $this->csv('monthly-report-'.str($town)->slug().'-'.$month->format('Y-m').'.csv',
            ['TODA', 'Name', 'Passengers carried', 'Missed pickups', 'Cancelled', 'Fares (PHP)', 'Discounts (PHP)', 'Discounted rides', 'Member drivers', 'Drivers who drove', 'Average rating', 'Complaints', 'SOS alerts', 'Warnings', 'Suspensions'],
            $r['todas']->map(fn ($t) => [$t['toda']->code, $t['toda']->name, $t['rides']['completed'], $t['rides']['no_show'], $t['rides']['cancelled'], $t['money']['fares'], $t['money']['discounts'], $t['money']['discounted_rides'],
                $t['drivers']['members'], $t['drivers']['drove'], $t['quality']['rating'], $t['quality']['complaints'], $t['quality']['sos'], $t['quality']['warnings'], $t['quality']['suspensions']]));
    }

    public function restrictions(Request $request, RoadRestrictionService $restrictions): View
    {
        $town = $this->town($request);
        $todas = $this->reports->todas($town);

        return view('lgu.restrictions', [
            'restrictions' => $restrictions->forTown($town),
            'boundaries' => $todas->map(fn ($t) => [
                'name' => $t->code,
                'points' => collect($t->boundary_polygon?->getGeometries()[0]?->getGeometries() ?? [])->map(fn ($p) => [$p->latitude, $p->longitude])->slice(0, -1)->values()->all(),
            ])->values(),
        ]);
    }

    private function registryFilters(Request $request): array
    {
        $status = $request->query('status');

        return [
            'status' => is_string($status) && isset(self::REGISTRY_STATUSES[$status]) ? $status : null,
            'toda' => is_string($request->query('toda')) && str()->isUuid($request->query('toda')) ? $request->query('toda') : null,
            'q' => is_string($request->query('q')) ? mb_substr(trim($request->query('q')), 0, 60) : null,
        ];
    }

    private function month(Request $request): CarbonImmutable
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month'))
            ? CarbonImmutable::createFromFormat('Y-m-d', $request->query('month').'-01')->startOfMonth()
            : CarbonImmutable::now()->subMonthNoOverflow()->startOfMonth();

        return $month->isAfter(CarbonImmutable::now()->startOfMonth()) ? CarbonImmutable::now()->startOfMonth() : $month;
    }

    private function csv(string $name, array $header, Collection $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads the peso sign and accents
            fputcsv($out, $header);
            foreach ($rows as $row) {
                // A leading =, +, - or @ would run as a formula in a spreadsheet.
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, $row));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
