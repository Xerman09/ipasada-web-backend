<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdCampaign;
use App\Services\ActivityLoggerService;
use App\Services\AdAnalyticsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Ad results: the overview of all campaigns, and the report for one advertiser. */
class AdAnalyticsController extends Controller
{
    public function __construct(private AdAnalyticsService $analytics, private ActivityLoggerService $logger) {}

    public function overview(): View
    {
        return view('admin.ads.overview', $this->analytics->overview());
    }

    /** A clean page for the advertiser: print it or save it as PDF from the browser. */
    public function report(AdCampaign $campaign): View
    {
        $campaign->load('advertiser');

        return view('admin.ads.report', ['campaign' => $campaign, 'stats' => $this->analytics->campaign($campaign), 'lastRollup' => AdAnalyticsService::lastRollup()]);
    }

    public function csv(AdCampaign $campaign): StreamedResponse
    {
        $campaign->load('advertiser');
        $rows = $this->analytics->csvRows($campaign);
        $this->logger->log('ad_report_downloaded', $campaign, null, ['format' => 'csv']);
        $name = 'ipasada-ad-report-'.Str::slug($campaign->name).'-'.now()->format('Ymd').'.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads ₱ and ñ correctly
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function refresh(): RedirectResponse
    {
        $this->analytics->rollupRecent();

        return back()->with('status', 'Ad numbers updated.');
    }
}
