<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Toda;
use App\Services\ActivityLoggerService;
use App\Services\TodaMonthlyReportService;
use App\Support\TownScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * TODA president tools: the monthly summary (a print-ready page for meetings and the LGU; admins
 * pick any TODA) and who is on duty right now.
 */
class TodaToolsController extends Controller
{
    public function __construct(private TodaMonthlyReportService $reports) {}

    public function monthly(Request $request): View
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $todas = $isAdmin ? TownScope::whereTown(Toda::query(), $user)->orderBy('code')->get(['id', 'code', 'name']) : collect();
        $toda = $isAdmin
            ? ($todas->firstWhere('id', $request->query('toda')) ? Toda::find($request->query('toda')) : null)
            : Toda::findOrFail($user->toda_id);

        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month'))
            ? CarbonImmutable::createFromFormat('Y-m-d', $request->query('month').'-01')->startOfMonth()
            : CarbonImmutable::now()->subMonthNoOverflow()->startOfMonth();
        if ($month->isAfter(CarbonImmutable::now()->startOfMonth())) {
            $month = CarbonImmutable::now()->startOfMonth();
        }

        if ($toda) {
            app(ActivityLoggerService::class)->log('toda_monthly_report_viewed', $toda, null, ['month' => $month->format('Y-m')]);
        }

        return view('reports.monthly', [
            'report' => $toda ? $this->reports->build($toda, $month) : null,
            'month' => $month,
            'todas' => $todas,
            'isAdmin' => $isAdmin,
            'route' => $isAdmin ? 'admin.reports.monthly' : 'toda.reports.monthly',
            'months' => collect(range(0, 11))->map(fn ($i) => CarbonImmutable::now()->startOfMonth()->subMonthsNoOverflow($i)),
        ]);
    }

    public function onDuty(Request $request): View
    {
        $toda = Toda::findOrFail($request->user()->toda_id);

        return view('toda.on-duty', ['toda' => $toda, 'rows' => $this->reports->onDuty($toda)]);
    }
}
