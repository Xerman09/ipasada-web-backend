<?php

use App\Http\Controllers\Api\V1\DriverInsightsController;
use App\Http\Controllers\Web\Admin;
use App\Http\Controllers\Web\AnnouncementManagerController;
use App\Http\Controllers\Web\Auth\LoginController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\DriverConductController;
use App\Http\Controllers\Web\EarningsReportController;
use App\Http\Controllers\Web\IncentiveManagerController;
use App\Http\Controllers\Web\Lgu;
use App\Http\Controllers\Web\LiveMapController;
use App\Http\Controllers\Web\LostItemController;
use App\Http\Controllers\Web\PublicTrackingController;
use App\Http\Controllers\Web\RatingsController;
use App\Http\Controllers\Web\ServiceReportController;
use App\Http\Controllers\Web\Toda;
use App\Http\Controllers\Web\TodaApplicationController;
use App\Http\Controllers\Web\TodaToolsController;
use App\Services\SystemHealthService;
use Illuminate\Broadcasting\BroadcastController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

/* ---------- Authentication ---------- */
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
    Route::get('/login/verify', [LoginController::class, 'verify'])->name('login.verify');
    Route::post('/login/verify', [LoginController::class, 'confirm'])->middleware('throttle:10,5')->name('login.confirm');
    Route::post('/login/resend', [LoginController::class, 'resend'])->middleware('throttle:5,10')->name('login.resend');
});
Route::post('/logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

// Session-authenticated private channel auth for the web portal (mobile uses /api/broadcasting/auth).
Route::match(['get', 'post'], '/broadcasting/auth', [BroadcastController::class, 'authenticate'])
    ->middleware(['auth']);

/* ---------- Uptime check for an outside monitor: 200 when healthy, 503 when not ---------- */
// Phase 33.2: where GCash / Maya send the person back after paying.
Route::get('/pay/{result}', fn (string $result) => view('payments.return', ['done' => $result === 'done', 'linked' => $result === 'linked']))
    ->whereIn('result', ['done', 'failed', 'linked'])->name('payments.return');

// VULN-024: strangers get only {"ok": ...}. The breakdown needs the X-Health-Token header to match
// HEALTH_TOKEN (never a query string, which lands in logs); no token set = nobody gets it.
Route::get('/health/ping', function (Request $request, SystemHealthService $health) {
    $services = $health->services();
    $scheduler = $health->scheduler()['ok'];
    // Phase 32.5: also the queue workers and Reverb (null = not used on this site).
    $queue = $health->queueWorker()['ok'];
    $reverb = $health->reverb();
    $ok = ! in_array(false, $services, true) && $scheduler && $queue !== false && $reverb !== false;

    $token = (string) config('operations.health_token');
    $monitor = $token !== '' && hash_equals($token, (string) $request->header('X-Health-Token', ''));
    if (! $monitor) {
        return response()->json(['ok' => $ok], $ok ? 200 : 503);
    }

    return response()->json(['ok' => $ok, 'database' => $services['Database'], 'redis' => $services['Redis'], 'scheduler' => $scheduler,
        'queue' => $queue, 'reverb' => $reverb], $ok ? 200 : 503);
})->middleware('throttle:60,1')->name('health.ping');

/* ---------- Public shared-trip tracking ---------- */
// 60 a minute per IP: the page polls every 10 s, so a whole family on one network fits, a token scan doesn't.
Route::get('/track/{shareToken}', [PublicTrackingController::class, 'show'])->middleware('throttle:60,1')->name('track.show');
Route::get('/track/{shareToken}/status', [PublicTrackingController::class, 'status'])->middleware('throttle:60,1')->name('track.status');

/* ---------- Public TODA registration (an admin approves before anything goes live) ---------- */
Route::prefix('toda-application')->name('toda-application.')->group(function () {
    Route::get('/', [TodaApplicationController::class, 'create'])->name('create');
    Route::post('/', [TodaApplicationController::class, 'store'])->middleware('throttle:5,60')->name('store');
    Route::get('/submitted', [TodaApplicationController::class, 'submitted'])->name('submitted');
    Route::get('/status', [TodaApplicationController::class, 'status'])->name('status');
    Route::post('/status', [TodaApplicationController::class, 'lookup'])->middleware('throttle:20,10')->name('lookup');
});

// Ad images, for the portal and the passenger app (ads are public content).
Route::get('/ads/image/{campaign}', [Admin\AdCampaignController::class, 'image'])->whereUuid('campaign')->middleware('throttle:240,1')->name('ads.image');

// Phase 22: a driver's yearly earnings summary, opened from the rider app with a 30-minute signed link.
Route::get('/earnings-summary/{driver}/{year}', [DriverInsightsController::class, 'summaryPage'])
    ->whereUuid('driver')->whereNumber('year')->middleware(['signed', 'throttle:30,1'])->name('earnings.summary');

/* ---------- Portal ---------- */
Route::middleware(['auth', 'role:SUPER_ADMIN,ADMIN,TODA_PRESIDENT,LGU,TODA_DISPATCHER'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/queue', [DashboardController::class, 'queue'])->middleware('role:SUPER_ADMIN,ADMIN,TODA_PRESIDENT,LGU')->name('dashboard.queue');

    /* Super Admin & Admin */
    Route::middleware(['role:SUPER_ADMIN,ADMIN', 'staff.area'])->prefix('admin')->name('admin.')->group(function () {
        Route::resource('todas', Admin\TodaManagementController::class)->except('show');
        Route::resource('terminals', Admin\TerminalGeofenceController::class)->except('show');

        Route::get('toda-applications', [Admin\TodaApplicationReviewController::class, 'index'])->name('toda-applications.index');
        Route::get('toda-applications/{application}', [Admin\TodaApplicationReviewController::class, 'show'])->whereUuid('application')->name('toda-applications.show');
        Route::get('toda-applications/{application}/documents/{document}', [Admin\TodaApplicationReviewController::class, 'document'])->whereUuid('application')->name('toda-applications.document');
        Route::post('toda-applications/{application}/ai-check', [Admin\TodaApplicationReviewController::class, 'aiCheck'])->whereUuid('application')->name('toda-applications.ai-check');
        Route::post('toda-applications/{application}/approve', [Admin\TodaApplicationReviewController::class, 'approve'])->whereUuid('application')->name('toda-applications.approve');
        Route::post('toda-applications/{application}/reject', [Admin\TodaApplicationReviewController::class, 'reject'])->whereUuid('application')->name('toda-applications.reject');

        Route::get('drivers', [Admin\AdminDriverAuditController::class, 'index'])->name('drivers.index');
        Route::get('drivers/{driver}', [Admin\AdminDriverAuditController::class, 'show'])->name('drivers.show');
        Route::get('drivers/{driver}/conduct', [DriverConductController::class, 'show'])->name('conduct.show');
        Route::post('drivers/{driver}/conduct', [DriverConductController::class, 'store'])->name('conduct.store');
        Route::post('drivers/{driver}/conduct/review', [DriverConductController::class, 'closeReview'])->name('conduct.review');
        Route::post('drivers/{driver}/assistance', [DriverConductController::class, 'assistance'])->name('conduct.assistance');
        Route::post('conduct/{action}/lift', [DriverConductController::class, 'lift'])->whereUuid('action')->name('conduct.lift');
        Route::get('drivers/{driver}/documents/{document}', [Admin\AdminDriverAuditController::class, 'document'])->name('drivers.document');
        Route::post('drivers/{driver}/approve', [Admin\AdminDriverAuditController::class, 'approve'])->name('drivers.approve');
        Route::post('drivers/{driver}/reject', [Admin\AdminDriverAuditController::class, 'reject'])->name('drivers.reject');
        Route::post('drivers/{driver}/documents/{document}/verify', [Admin\AdminDriverAuditController::class, 'verifyDocument'])->name('drivers.verify-document');

        Route::resource('users', Admin\UserManagementController::class)->only(['index', 'create', 'store', 'edit', 'update']);
        // Phase 41: only a super admin or a general admin (no staff role) reaches admin.users.*.
        Route::post('users/{user}/store-reviewer', [Admin\UserManagementController::class, 'storeReviewer'])->whereUuid('user')->name('users.store-reviewer');

        Route::get('renewals', [Admin\RenewalReviewController::class, 'index'])->name('renewals.index');
        Route::get('renewals/{renewal}', [Admin\RenewalReviewController::class, 'show'])->whereUuid('renewal')->name('renewals.show');
        Route::get('renewals/{renewal}/file', [Admin\RenewalReviewController::class, 'file'])->whereUuid('renewal')->name('renewals.file');
        Route::post('renewals/{renewal}/approve', [Admin\RenewalReviewController::class, 'approve'])->whereUuid('renewal')->name('renewals.approve');
        Route::post('renewals/{renewal}/reject', [Admin\RenewalReviewController::class, 'reject'])->whereUuid('renewal')->name('renewals.reject');

        Route::get('discounts', [Admin\DiscountReviewController::class, 'index'])->name('discounts.index');
        Route::get('discounts/{application}', [Admin\DiscountReviewController::class, 'show'])->whereUuid('application')->name('discounts.show');
        Route::get('discounts/{application}/image', [Admin\DiscountReviewController::class, 'image'])->whereUuid('application')->name('discounts.image');
        Route::post('discounts/{application}/approve', [Admin\DiscountReviewController::class, 'approve'])->whereUuid('application')->name('discounts.approve');
        Route::post('discounts/{application}/reject', [Admin\DiscountReviewController::class, 'reject'])->whereUuid('application')->name('discounts.reject');

        Route::get('fraud', [Admin\FraudFlagController::class, 'index'])->name('fraud.index');
        Route::post('fraud/scan', [Admin\FraudFlagController::class, 'scanNow'])->name('fraud.scan');
        Route::post('fraud/{flag}/review', [Admin\FraudFlagController::class, 'review'])->whereUuid('flag')->name('fraud.review');
        Route::get('lost-items', [LostItemController::class, 'index'])->name('lost-items.index');
        Route::post('lost-items/{item}', [LostItemController::class, 'update'])->whereUuid('item')->name('lost-items.update');

        Route::get('privacy', [Admin\PrivacyController::class, 'index'])->name('privacy.index');
        Route::post('privacy/requests', [Admin\PrivacyController::class, 'storeRequest'])->name('privacy.requests.store');
        Route::get('privacy/requests/{dataRequest}', [Admin\PrivacyController::class, 'showRequest'])->whereUuid('dataRequest')->name('privacy.requests.show');
        Route::get('privacy/requests/{dataRequest}/export', [Admin\PrivacyController::class, 'export'])->whereUuid('dataRequest')->name('privacy.requests.export');
        Route::post('privacy/requests/{dataRequest}/erase', [Admin\PrivacyController::class, 'erase'])->whereUuid('dataRequest')->name('privacy.requests.erase');
        Route::post('privacy/requests/{dataRequest}/close', [Admin\PrivacyController::class, 'closeRequest'])->whereUuid('dataRequest')->name('privacy.requests.close');
        Route::post('privacy/breaches', [Admin\PrivacyController::class, 'storeBreach'])->name('privacy.breaches.store');
        Route::post('privacy/breaches/{breach}', [Admin\PrivacyController::class, 'updateBreach'])->whereUuid('breach')->name('privacy.breaches.update');
        Route::post('privacy/retention', [Admin\PrivacyController::class, 'updateRetention'])->name('privacy.retention.update');

        Route::get('blacklist', [Admin\BlacklistController::class, 'index'])->name('blacklist.index');
        Route::post('blacklist', [Admin\BlacklistController::class, 'store'])->name('blacklist.store');

        Route::get('ratings', [RatingsController::class, 'index'])->name('ratings.index');
        Route::get('earnings', [EarningsReportController::class, 'index'])->name('earnings.index');
        Route::get('reports/service', [ServiceReportController::class, 'index'])->name('reports.service');
        Route::get('reports/monthly', [TodaToolsController::class, 'monthly'])->name('reports.monthly');
        Route::get('rides', [Admin\RideLogController::class, 'index'])->name('rides.index');
        Route::get('rides/{ride}', [Admin\RideLogController::class, 'show'])->whereUuid('ride')->name('rides.show');
        Route::post('rides/{ride}/refund', [Admin\MoneyAdjustmentController::class, 'refund'])->whereUuid('ride')->name('rides.refund');

        Route::get('fare-changes', [Admin\FareChangeController::class, 'index'])->name('fare-changes.index');
        Route::post('fare-changes/{fareRequest}/approve', [Admin\FareChangeController::class, 'approve'])->whereUuid('fareRequest')->name('fare-changes.approve');
        Route::post('fare-changes/{fareRequest}/reject', [Admin\FareChangeController::class, 'reject'])->whereUuid('fareRequest')->name('fare-changes.reject');

        Route::get('incentives', [IncentiveManagerController::class, 'index'])->name('incentives.index');
        Route::post('incentives', [IncentiveManagerController::class, 'store'])->name('incentives.store');
        Route::post('incentives/{incentiveId}/toggle', [IncentiveManagerController::class, 'toggle'])->whereUuid('incentiveId')->name('incentives.toggle');
        Route::get('promos', [Admin\PromoCodeController::class, 'index'])->name('promos.index');
        Route::post('promos', [Admin\PromoCodeController::class, 'store'])->name('promos.store');
        Route::post('promos/{promoId}/toggle', [Admin\PromoCodeController::class, 'toggle'])->whereUuid('promoId')->name('promos.toggle');
        Route::get('achievements', [Admin\AchievementController::class, 'index'])->name('achievements.index');
        Route::post('achievements', [Admin\AchievementController::class, 'store'])->name('achievements.store');
        Route::put('achievements/{achievementId}', [Admin\AchievementController::class, 'update'])->whereUuid('achievementId')->name('achievements.update');
        Route::post('achievements/{achievementId}/toggle', [Admin\AchievementController::class, 'toggle'])->whereUuid('achievementId')->name('achievements.toggle');
        // Phase 44
        Route::get('seasons', [Admin\SeasonController::class, 'index'])->name('seasons.index');
        Route::post('seasons', [Admin\SeasonController::class, 'store'])->name('seasons.store');
        Route::put('seasons/{seasonId}', [Admin\SeasonController::class, 'update'])->whereUuid('seasonId')->name('seasons.update');
        Route::post('seasons/{seasonId}/toggle', [Admin\SeasonController::class, 'toggle'])->whereUuid('seasonId')->name('seasons.toggle');
        Route::get('adjustments', [Admin\MoneyAdjustmentController::class, 'index'])->name('adjustments.index');
        Route::post('adjustments', [Admin\MoneyAdjustmentController::class, 'store'])->name('adjustments.store');
        Route::post('adjustments/{adjustment}/approve', [Admin\MoneyAdjustmentController::class, 'approve'])->whereUuid('adjustment')->name('adjustments.approve');
        Route::post('adjustments/{adjustment}/reject', [Admin\MoneyAdjustmentController::class, 'reject'])->whereUuid('adjustment')->name('adjustments.reject');
        // Phase 45.8
        Route::get('payouts', [Admin\DriverPayoutController::class, 'index'])->name('payouts.index');
        Route::get('payouts/{payout}', [Admin\DriverPayoutController::class, 'show'])->whereUuid('payout')->name('payouts.show');
        Route::post('payouts/{payout}/approve', [Admin\DriverPayoutController::class, 'approve'])->whereUuid('payout')->name('payouts.approve');
        Route::post('payouts/{payout}/todas/{toda}/send', [Admin\DriverPayoutController::class, 'send'])->whereUuid(['payout', 'toda'])->name('payouts.send');
        Route::post('payout-lines/{line}/release', [Admin\DriverPayoutController::class, 'release'])->whereUuid('line')->name('payouts.release');
        Route::post('payout-lines/{line}/resolve', [Admin\DriverPayoutController::class, 'resolve'])->whereUuid('line')->name('payouts.resolve');
        // Phase 45.9
        Route::get('pitaka', [Admin\PitakaController::class, 'index'])->name('pitaka.index');
        Route::get('pitaka/{passenger}', [Admin\PitakaController::class, 'show'])->whereUuid('passenger')->name('pitaka.show');
        Route::post('pitaka/{passenger}/adjust', [Admin\PitakaController::class, 'adjust'])->whereUuid('passenger')->name('pitaka.adjust');
        Route::post('pitaka/{passenger}/freeze', [Admin\PitakaController::class, 'freeze'])->whereUuid('passenger')->name('pitaka.freeze');
        Route::post('pitaka/{passenger}/unfreeze', [Admin\PitakaController::class, 'unfreeze'])->whereUuid('passenger')->name('pitaka.unfreeze');
        Route::post('item-refunds/{refund}/approve', [Admin\MoneyAdjustmentController::class, 'approveItemRefund'])->whereUuid('refund')->name('item-refunds.approve');
        Route::post('item-refunds/{refund}/decline', [Admin\MoneyAdjustmentController::class, 'declineItemRefund'])->whereUuid('refund')->name('item-refunds.decline');

        Route::get('passengers', [Admin\PassengerManagementController::class, 'index'])->name('passengers.index');
        Route::get('passengers/{passenger}', [Admin\PassengerManagementController::class, 'show'])->whereUuid('passenger')->name('passengers.show');
        Route::post('passengers/{passenger}/suspend', [Admin\PassengerManagementController::class, 'suspend'])->whereUuid('passenger')->name('passengers.suspend');
        Route::post('passengers/{passenger}/unsuspend', [Admin\PassengerManagementController::class, 'unsuspend'])->whereUuid('passenger')->name('passengers.unsuspend');
        Route::post('passengers/{passenger}/settle-penalty', [Admin\PassengerManagementController::class, 'settlePenalty'])->whereUuid('passenger')->name('passengers.settle-penalty');

        Route::get('announcements', [AnnouncementManagerController::class, 'index'])->name('announcements.index');
        Route::post('announcements', [AnnouncementManagerController::class, 'store'])->name('announcements.store');
        Route::post('announcements/{announcement}/end', [AnnouncementManagerController::class, 'end'])->whereUuid('announcement')->name('announcements.end');

        Route::get('live-map', [LiveMapController::class, 'index'])->name('live-map.index');
        Route::get('live-map/feed', [LiveMapController::class, 'feed'])->name('live-map.feed');

        Route::get('support', [Admin\SupportTicketController::class, 'index'])->name('support.index');
        // Phase 37.5: the on-call rota for late requests.
        Route::get('support/on-call', [Admin\SupportOnCallController::class, 'index'])->name('support.on-call.index');
        Route::post('support/on-call', [Admin\SupportOnCallController::class, 'store'])->name('support.on-call.store');
        Route::delete('support/on-call/{shift}', [Admin\SupportOnCallController::class, 'destroy'])->whereUuid('shift')->name('support.on-call.destroy');
        Route::get('support/{ticket}', [Admin\SupportTicketController::class, 'show'])->whereUuid('ticket')->name('support.show');
        Route::post('support/{ticket}/reply', [Admin\SupportTicketController::class, 'reply'])->whereUuid('ticket')->name('support.reply');
        Route::post('support/{ticket}/hand-over', [Admin\SupportTicketController::class, 'handOver'])->whereUuid('ticket')->name('support.hand-over');

        Route::get('sos', [Admin\LiveSosCommandCenterController::class, 'index'])->name('sos.index');
        Route::get('sos/feed', [Admin\LiveSosCommandCenterController::class, 'feed'])->name('sos.feed');
        Route::post('sos/{incident}/status', [Admin\LiveSosCommandCenterController::class, 'updateStatus'])->name('sos.status');
        Route::post('sos/ride-checks/{check}', [Admin\LiveSosCommandCenterController::class, 'checkRide'])->whereUuid('check')->name('sos.ride-check');

        Route::get('config', [Admin\SystemConfigController::class, 'index'])->name('config.index');
        Route::put('config', [Admin\SystemConfigController::class, 'update'])->name('config.update');

        Route::get('audit', [Admin\AuditLogController::class, 'index'])->name('audit.index');

        Route::get('health', [Admin\SystemHealthController::class, 'index'])->name('health.index');
        Route::post('health/jobs/{uuid}/retry', [Admin\SystemHealthController::class, 'retryJob'])->whereUuid('uuid')->name('health.retry');
        Route::post('health/jobs/{uuid}/forget', [Admin\SystemHealthController::class, 'forgetJob'])->whereUuid('uuid')->name('health.forget');

        Route::get('content/faqs', [Admin\ContentController::class, 'faqs'])->name('content.faqs');
        Route::post('content/faqs', [Admin\ContentController::class, 'storeFaq'])->name('content.faqs.store');
        Route::put('content/faqs/{article}', [Admin\ContentController::class, 'updateFaq'])->whereUuid('article')->name('content.faqs.update');
        Route::delete('content/faqs/{article}', [Admin\ContentController::class, 'destroyFaq'])->whereUuid('article')->name('content.faqs.destroy');
        Route::get('content/legal', [Admin\ContentController::class, 'legal'])->name('content.legal');
        Route::post('content/legal/draft', [Admin\ContentController::class, 'saveDraft'])->name('content.legal.draft');
        Route::post('content/legal/{document}/publish', [Admin\ContentController::class, 'publish'])->whereUuid('document')->name('content.legal.publish');
        Route::delete('content/legal/{document}', [Admin\ContentController::class, 'discardDraft'])->whereUuid('document')->name('content.legal.discard');

        Route::get('ads', [Admin\AdCampaignController::class, 'index'])->name('ads.index');
        Route::get('ads/create', [Admin\AdCampaignController::class, 'create'])->name('ads.create');
        Route::post('ads', [Admin\AdCampaignController::class, 'store'])->name('ads.store');
        Route::get('ads/overview', [Admin\AdAnalyticsController::class, 'overview'])->name('ads.overview');
        Route::post('ads/stats/refresh', [Admin\AdAnalyticsController::class, 'refresh'])->middleware('throttle:10,1')->name('ads.refresh');
        Route::get('ads/{campaign}/report', [Admin\AdAnalyticsController::class, 'report'])->whereUuid('campaign')->name('ads.report');
        Route::get('ads/{campaign}/report.csv', [Admin\AdAnalyticsController::class, 'csv'])->whereUuid('campaign')->name('ads.csv');
        Route::get('ads/advertisers', [Admin\AdvertiserController::class, 'index'])->name('ads.advertisers.index');
        Route::post('ads/advertisers', [Admin\AdvertiserController::class, 'store'])->name('ads.advertisers.store');
        Route::put('ads/advertisers/{advertiser}', [Admin\AdvertiserController::class, 'update'])->whereUuid('advertiser')->name('ads.advertisers.update');
        Route::get('ads/{campaign}', [Admin\AdCampaignController::class, 'show'])->whereUuid('campaign')->name('ads.show');
        Route::get('ads/{campaign}/edit', [Admin\AdCampaignController::class, 'edit'])->whereUuid('campaign')->name('ads.edit');
        Route::put('ads/{campaign}', [Admin\AdCampaignController::class, 'update'])->whereUuid('campaign')->name('ads.update');
        Route::delete('ads/{campaign}', [Admin\AdCampaignController::class, 'destroy'])->whereUuid('campaign')->name('ads.destroy');
        // Phase 33.8: monthly invoices for advertisers (per 1,000 views plus per tap).
        Route::get('ad-invoices', [Admin\AdInvoiceController::class, 'index'])->name('ad-invoices.index');
        Route::post('ad-invoices/generate', [Admin\AdInvoiceController::class, 'generate'])->middleware('throttle:10,1')->name('ad-invoices.generate');
        Route::get('ad-invoices/{invoice}', [Admin\AdInvoiceController::class, 'show'])->whereUuid('invoice')->name('ad-invoices.show');
        Route::post('ad-invoices/{invoice}/paid', [Admin\AdInvoiceController::class, 'markPaid'])->whereUuid('invoice')->name('ad-invoices.paid');
        Route::post('ad-invoices/{invoice}/pay-link', [Admin\AdInvoiceController::class, 'payLink'])->whereUuid('invoice')->middleware('throttle:20,1')->name('ad-invoices.pay-link');
        Route::post('ad-invoices/{invoice}/void', [Admin\AdInvoiceController::class, 'void'])->whereUuid('invoice')->name('ad-invoices.void');
        foreach (['submit', 'withdraw', 'approve', 'reject', 'pause', 'resume', 'end'] as $step) {
            Route::post("ads/{campaign}/{$step}", [Admin\AdCampaignController::class, $step])->whereUuid('campaign')->name("ads.{$step}");
        }

        // Phase 28: the towns iPasada runs in, set up from another town and compared side by side.
        Route::get('towns/compare', [Admin\TownController::class, 'compare'])->name('towns.compare');
        Route::resource('towns', Admin\TownController::class)->except(['show', 'destroy'])->whereUuid('town');

        // Phase 25: town fare ordinances and roads closed to tricycles.
        Route::get('ordinances', [Admin\FareOrdinanceController::class, 'index'])->name('ordinances.index');
        Route::post('ordinances', [Admin\FareOrdinanceController::class, 'store'])->name('ordinances.store');
        Route::delete('ordinances/{ordinance}', [Admin\FareOrdinanceController::class, 'destroy'])->whereUuid('ordinance')->name('ordinances.destroy');
        Route::resource('restrictions', Admin\RoadRestrictionController::class)->except('show')->whereUuid('restriction');

        Route::get('releases', [Admin\AppReleaseManagerController::class, 'index'])->name('releases.index');
        Route::post('releases', [Admin\AppReleaseManagerController::class, 'store'])->name('releases.store');
        Route::patch('releases/{release}', [Admin\AppReleaseManagerController::class, 'update'])->name('releases.update');
    });

    /* Phase 25: the town's read-only view (an LGU account, or an admin picking a town) */
    Route::middleware(['role:SUPER_ADMIN,ADMIN,LGU', 'lgu.scope'])->prefix('town')->name('lgu.')->group(function () {
        Route::get('/', [Lgu\LguController::class, 'overview'])->name('overview');
        Route::get('registry', [Lgu\LguController::class, 'registry'])->name('registry');
        Route::get('registry.csv', [Lgu\LguController::class, 'registryCsv'])->name('registry.csv');
        Route::get('fares', [Lgu\LguController::class, 'fares'])->name('fares');
        Route::get('safety', [Lgu\LguController::class, 'safety'])->name('safety');
        Route::get('reports/monthly', [Lgu\LguController::class, 'monthly'])->name('reports.monthly');
        Route::get('reports/monthly.csv', [Lgu\LguController::class, 'monthlyCsv'])->name('reports.monthly.csv');
        Route::get('restrictions', [Lgu\LguController::class, 'restrictions'])->name('restrictions');
    });

    /* Book a ride: the TODA president and the TODA's dispatchers (Phase 39.3), hard-scoped to users.toda_id */
    Route::middleware(['role:TODA_PRESIDENT,TODA_DISPATCHER', 'toda.scope'])->prefix('toda')->name('toda.')->group(function () {
        Route::get('book', [Toda\AssistedBookingController::class, 'index'])->name('bookings.index');
        Route::get('book/feed', [Toda\AssistedBookingController::class, 'feed'])->name('bookings.feed');
        Route::post('book/quote', [Toda\AssistedBookingController::class, 'quote'])->name('bookings.quote');
        Route::post('book', [Toda\AssistedBookingController::class, 'store'])->middleware('throttle:30,1')->name('bookings.store');
        Route::post('book/{bookingId}/cancel', [Toda\AssistedBookingController::class, 'cancel'])->whereUuid('bookingId')->name('bookings.cancel');
    });

    /* TODA President (hard-scoped to users.toda_id) */
    Route::middleware(['role:TODA_PRESIDENT', 'toda.scope'])->prefix('toda')->name('toda.')->group(function () {
        Route::get('queue', [Toda\TodaQueueMonitorController::class, 'index'])->name('queue.index');
        Route::post('queue/{entry}/move', [Toda\TodaQueueMonitorController::class, 'move'])->name('queue.move');
        Route::post('queue/{entry}/remove', [Toda\TodaQueueMonitorController::class, 'remove'])->name('queue.remove');
        Route::get('terminals/{terminal}', [Toda\TodaQueueMonitorController::class, 'terminal'])->name('terminals.show');

        Route::get('ratings', [RatingsController::class, 'index'])->name('ratings.index');
        Route::get('earnings', [EarningsReportController::class, 'index'])->name('earnings.index');
        Route::get('reports/service', [ServiceReportController::class, 'index'])->name('reports.service');
        Route::get('reports/monthly', [TodaToolsController::class, 'monthly'])->name('reports.monthly');
        Route::get('on-duty', [TodaToolsController::class, 'onDuty'])->name('on-duty.index');
        Route::get('rides', [Admin\RideLogController::class, 'index'])->name('rides.index');
        Route::get('rides/{ride}', [Admin\RideLogController::class, 'show'])->whereUuid('ride')->name('rides.show');
        Route::get('drivers/{driver}/conduct', [DriverConductController::class, 'show'])->name('conduct.show');
        Route::post('drivers/{driver}/conduct', [DriverConductController::class, 'store'])->name('conduct.store');
        Route::post('drivers/{driver}/conduct/review', [DriverConductController::class, 'closeReview'])->name('conduct.review');
        Route::post('drivers/{driver}/assistance', [DriverConductController::class, 'assistance'])->name('conduct.assistance');
        // Phase 26: complaints about this TODA's rides, with deadlines.
        Route::get('complaints', [Toda\TodaComplaintController::class, 'index'])->name('complaints.index');
        Route::get('complaints/{ticket}', [Toda\TodaComplaintController::class, 'show'])->whereUuid('ticket')->name('complaints.show');
        Route::post('complaints/{ticket}/reply', [Toda\TodaComplaintController::class, 'reply'])->whereUuid('ticket')->name('complaints.reply');
        Route::post('complaints/{ticket}/hand-over', [Toda\TodaComplaintController::class, 'handOver'])->whereUuid('ticket')->name('complaints.hand-over');
        Route::get('announcements', [AnnouncementManagerController::class, 'index'])->name('announcements.index');
        Route::post('announcements', [AnnouncementManagerController::class, 'store'])->name('announcements.store');
        Route::post('announcements/{announcement}/end', [AnnouncementManagerController::class, 'end'])->whereUuid('announcement')->name('announcements.end');
        Route::get('live-map', [LiveMapController::class, 'index'])->name('live-map.index');
        Route::get('live-map/feed', [LiveMapController::class, 'feed'])->name('live-map.feed');
        Route::get('lost-items', [LostItemController::class, 'index'])->name('lost-items.index');
        Route::post('lost-items/{item}', [LostItemController::class, 'update'])->whereUuid('item')->name('lost-items.update');

        // Phase 45.8: hand out the weekly payout.
        Route::get('payouts', [Toda\TodaPayoutController::class, 'index'])->name('payouts.index');
        Route::post('payouts/{line}/paid', [Toda\TodaPayoutController::class, 'paid'])->whereUuid('line')->name('payouts.paid');

        Route::get('vetting', [Toda\DriverVettingController::class, 'index'])->name('vetting.index');
        Route::post('vetting/{membership}/endorse', [Toda\DriverVettingController::class, 'endorse'])->name('vetting.endorse');
        Route::post('vetting/{membership}/reject', [Toda\DriverVettingController::class, 'reject'])->name('vetting.reject');

        Route::get('fares', [Toda\FareScheduleController::class, 'index'])->name('fares.index');
        Route::put('fares', [Toda\FareScheduleController::class, 'updateFares'])->name('fares.update');
        Route::post('fares/peak-hours', [Toda\FareScheduleController::class, 'storePeak'])->name('fares.peak.store');
        Route::delete('fares/peak-hours/{peak}', [Toda\FareScheduleController::class, 'destroyPeak'])->name('fares.peak.destroy');
        Route::post('fares/requests/{fareRequest}/withdraw', [Toda\FareScheduleController::class, 'withdraw'])->whereUuid('fareRequest')->name('fares.withdraw');
        Route::put('area', [Toda\FareScheduleController::class, 'updateArea'])->name('area.update');
        Route::put('pabili-limit', [Toda\FareScheduleController::class, 'updatePabiliLimit'])->name('pabili-limit.update');

        Route::get('qr', [Toda\DestinationQrGeneratorController::class, 'index'])->name('qr.index');
        Route::post('qr', [Toda\DestinationQrGeneratorController::class, 'store'])->name('qr.store');
        Route::get('qr/{qr}/poster', [Toda\DestinationQrGeneratorController::class, 'poster'])->name('qr.poster');
        Route::delete('qr/{qr}', [Toda\DestinationQrGeneratorController::class, 'destroy'])->name('qr.destroy');

        Route::post('book/codes', [Toda\AssistedBookingController::class, 'codes'])->name('bookings.codes');
        // Phase 39.3: terminal staff who book rides for the TODA.
        Route::get('dispatchers', [Toda\DispatcherController::class, 'index'])->name('dispatchers.index');
        Route::post('dispatchers', [Toda\DispatcherController::class, 'store'])->name('dispatchers.store');
        Route::post('dispatchers/{dispatcherId}/toggle', [Toda\DispatcherController::class, 'toggle'])->whereUuid('dispatcherId')->name('dispatchers.toggle');

        Route::get('incentives', [IncentiveManagerController::class, 'index'])->name('incentives.index');
        Route::post('incentives', [IncentiveManagerController::class, 'store'])->name('incentives.store');
        Route::post('incentives/{incentiveId}/toggle', [IncentiveManagerController::class, 'toggle'])->whereUuid('incentiveId')->name('incentives.toggle');
        Route::post('incentives/awards/{awardId}/paid', [IncentiveManagerController::class, 'markPaid'])->whereUuid('awardId')->name('incentives.paid');

        Route::get('wallet', [Toda\TodaWalletController::class, 'index'])->name('wallet.index');
        Route::post('wallet/{wallet}/credit', [Toda\TodaWalletController::class, 'credit'])->middleware('throttle:20,1')->name('wallet.credit');
    });
});
