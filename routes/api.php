<?php

use App\Http\Controllers\Api\V1\AchievementController;
use App\Http\Controllers\Api\V1\AdController;
use App\Http\Controllers\Api\V1\AdminDriverApprovalController;
use App\Http\Controllers\Api\V1\AnnouncementController;
use App\Http\Controllers\Api\V1\AppReleaseController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ContentController;
use App\Http\Controllers\Api\V1\DestinationQrController;
use App\Http\Controllers\Api\V1\DiscountApplicationController;
use App\Http\Controllers\Api\V1\DriverAccountController;
use App\Http\Controllers\Api\V1\DriverConductNoticeController;
use App\Http\Controllers\Api\V1\DriverDemandHintController;
use App\Http\Controllers\Api\V1\DriverIncentiveController;
use App\Http\Controllers\Api\V1\DriverInsightsController;
use App\Http\Controllers\Api\V1\DriverLocationController;
use App\Http\Controllers\Api\V1\DriverOfferController;
use App\Http\Controllers\Api\V1\DriverOnboardingController;
use App\Http\Controllers\Api\V1\DriverPayoutController;
use App\Http\Controllers\Api\V1\DriverQueueController;
use App\Http\Controllers\Api\V1\DriverRenewalController;
use App\Http\Controllers\Api\V1\DriverTripHistoryController;
use App\Http\Controllers\Api\V1\DriverWalletController;
use App\Http\Controllers\Api\V1\FareEstimateController;
use App\Http\Controllers\Api\V1\GatewayWebhookController;
use App\Http\Controllers\Api\V1\InboxController;
use App\Http\Controllers\Api\V1\KycController;
use App\Http\Controllers\Api\V1\MyTownController;
use App\Http\Controllers\Api\V1\PassengerAccountController;
use App\Http\Controllers\Api\V1\PassengerBookingController;
use App\Http\Controllers\Api\V1\PassengerPlacesController;
use App\Http\Controllers\Api\V1\PassengerRewardController;
use App\Http\Controllers\Api\V1\PaymentWebhookController;
use App\Http\Controllers\Api\V1\PitakaController;
use App\Http\Controllers\Api\V1\ScheduledRideController;
use App\Http\Controllers\Api\V1\SeasonController;
use App\Http\Controllers\Api\V1\SmsInboundController;
use App\Http\Controllers\Api\V1\SosController;
use App\Http\Controllers\Api\V1\SupportTicketController;
use App\Http\Controllers\Api\V1\TodaPresidentController;
use App\Http\Controllers\Api\V1\TownWaitlistController;
use App\Http\Controllers\Api\V1\TripExecutionController;
use App\Http\Controllers\Api\V1\TripSafetyController;
use App\Http\Controllers\Api\V1\VehicleCareController;
use App\Http\Controllers\Api\V1\WalletLinkController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Connectivity check for the mobile app.
    Route::get('/ping', fn () => [
        'app' => 'iTrike',
        'status' => 'ok',
        'time' => now()->toIso8601String(),
    ]);

    // Printed destination and terminal QR posters (Task 5.2). Public: posters are scanned before sign-in.
    Route::get('/qr/{hash}', [DestinationQrController::class, 'show'])->middleware('throttle:60,1');
    // Phase 21: book by text, forwarded by the SMS provider (off until SMS_INBOUND_SECRET is set).
    Route::post('/sms/inbound', SmsInboundController::class)->middleware('throttle:120,1');

    Route::prefix('auth')->group(function () {
        // OtpService enforces its own 3-per-hour limit; this guards the sign-up/sign-in endpoints.
        Route::middleware('throttle:20,1')->group(function () {
            Route::post('/otp/send', [AuthController::class, 'sendOtp']);
            Route::post('/register-passenger', [AuthController::class, 'registerPassenger']);
            Route::post('/register-driver', [AuthController::class, 'registerDriver']);
            Route::post('/login', [AuthController::class, 'login']);
        });

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/fcm-token', [AuthController::class, 'updateFcmToken']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    // Driver onboarding gates 1-4 (Task 3.1).
    Route::prefix('driver')->middleware(['auth:sanctum', 'role:DRIVER'])->group(function () {
        Route::get('/todas', [DriverOnboardingController::class, 'todas']);
        Route::get('/onboarding', [DriverOnboardingController::class, 'show']);
        Route::post('/profile', [DriverOnboardingController::class, 'updateProfile']);
        Route::post('/documents', [DriverOnboardingController::class, 'uploadDocument'])->middleware('throttle:30,60');
        Route::post('/vehicle', [DriverOnboardingController::class, 'registerVehicle']);
        Route::post('/submit', [DriverOnboardingController::class, 'submit']);
    });

    // Terminal queue (Task 4.4). Joining is limited to stop retry floods against the selfie vendor.
    Route::prefix('driver/queue')->middleware(['auth:sanctum'])->group(function () {
        Route::middleware(['role:DRIVER', 'driver.approved'])->group(function () {
            Route::post('/join', [DriverQueueController::class, 'join'])->middleware('throttle:10,1');
            Route::post('/checkin-qr', [DriverQueueController::class, 'checkinQr'])->middleware('throttle:10,1');
            Route::post('/heartbeat', [DriverQueueController::class, 'heartbeat'])->middleware('throttle:12,1');
            Route::post('/selfie-check', [DriverQueueController::class, 'selfieCheck'])->middleware('throttle:10,1');
            Route::post('/leave', [DriverQueueController::class, 'leave']);
            Route::get('/status', [DriverQueueController::class, 'status']);
            Route::get('/terminals', [DriverQueueController::class, 'terminals']);
        });
        Route::post('/depart-walkin', [DriverQueueController::class, 'departWalkin'])->middleware('role:DRIVER,TODA_PRESIDENT');
    });

    // Booking and dispatch (Task 6.1).
    Route::prefix('passenger/bookings')->middleware(['auth:sanctum', 'role:PASSENGER'])->group(function () {
        Route::get('/', [PassengerBookingController::class, 'index']);
        Route::post('/', [PassengerBookingController::class, 'store'])->middleware('throttle:10,1');
        Route::get('/{booking}', [PassengerBookingController::class, 'show'])->whereUuid('booking');
        Route::post('/{booking}/rating', [PassengerBookingController::class, 'rate'])->whereUuid('booking')->middleware('throttle:10,1');
        Route::post('/{booking}/cancel', [PassengerBookingController::class, 'cancel'])->whereUuid('booking')->middleware('throttle:10,1');
        Route::get('/{booking}/payment', [PassengerBookingController::class, 'payment'])->whereUuid('booking')->middleware('throttle:20,1');
        Route::post('/{booking}/item-refund', [PassengerBookingController::class, 'itemRefund'])->whereUuid('booking')->middleware('throttle:5,60');
    });
    // The passenger's own account (Account tab).
    // Phase 41: drivers too (both app stores require in-app account deletion).
    Route::delete('/me', [PassengerAccountController::class, 'destroy'])->middleware(['auth:sanctum', 'role:PASSENGER,DRIVER', 'throttle:5,1']);
    Route::prefix('me')->middleware(['auth:sanctum', 'role:PASSENGER'])->group(function () {
        Route::patch('/profile', [PassengerAccountController::class, 'update'])->middleware('throttle:20,1');
        Route::patch('/preferences', [PassengerAccountController::class, 'updatePreferences'])->middleware('throttle:30,1');
        // Phase 33.7: linked GCash / Maya accounts.
        Route::get('/wallet-links', [WalletLinkController::class, 'index']);
        Route::post('/wallet-links', [WalletLinkController::class, 'store'])->middleware('throttle:10,1');
        Route::delete('/wallet-links/{link}', [WalletLinkController::class, 'destroy'])->whereUuid('link')->middleware('throttle:10,1');
        Route::get('/consents', [PassengerAccountController::class, 'consents']);
        Route::get('/discount', [DiscountApplicationController::class, 'show']);
        Route::post('/discount', [DiscountApplicationController::class, 'store'])->middleware('throttle:5,60');
        Route::get('/data-export', [PassengerAccountController::class, 'export'])->middleware('throttle:5,60');
    });
    // Help center FAQs and the published Terms / Privacy Policy (edited in the portal; public).
    Route::get('/content/faqs', [ContentController::class, 'faqs'])->middleware('throttle:60,1');
    Route::get('/content/legal/{slug}', [ContentController::class, 'legal'])->whereIn('slug', ['terms', 'privacy'])->middleware('throttle:60,1');
    // "We updated our Terms": what the signed-in user must accept again, and recording it.
    Route::middleware(['auth:sanctum', 'role:PASSENGER,DRIVER'])->group(function () {
        Route::get('/me/consents/pending', [ContentController::class, 'pending']);
        Route::post('/me/consents/accept', [ContentController::class, 'accept'])->middleware('throttle:10,1');
    });
    // Notifications inbox in both apps (a copy of every push), and the passenger's lost item reports.
    Route::prefix('me')->middleware(['auth:sanctum', 'role:PASSENGER,DRIVER'])->group(function () {
        Route::get('/notifications', [InboxController::class, 'index']);
        Route::post('/notifications/read', [InboxController::class, 'markRead'])->middleware('throttle:30,1');
    });
    Route::get('/me/lost-items', [InboxController::class, 'lostItems'])->middleware(['auth:sanctum', 'role:PASSENGER']);
    // Book ahead and regular rides (Phase 20).
    Route::middleware(['auth:sanctum', 'role:PASSENGER'])->group(function () {
        Route::get('/passenger/scheduled-rides', [ScheduledRideController::class, 'index']);
        Route::post('/passenger/scheduled-rides', [ScheduledRideController::class, 'store'])->middleware('throttle:20,1');
        Route::post('/passenger/scheduled-rides/{ride}/cancel', [ScheduledRideController::class, 'cancel'])->whereUuid('ride');
        Route::post('/passenger/recurring-rides', [ScheduledRideController::class, 'storeRepeat'])->middleware('throttle:10,1');
        Route::delete('/passenger/recurring-rides/{rule}', [ScheduledRideController::class, 'stopRepeat'])->whereUuid('rule');
    });
    Route::middleware(['auth:sanctum', 'role:DRIVER', 'driver.approved'])->group(function () {
        Route::get('/driver/scheduled-rides', [ScheduledRideController::class, 'driverIndex']);
        Route::post('/driver/scheduled-rides/{ride}/accept', [ScheduledRideController::class, 'accept'])->whereUuid('ride')->middleware('throttle:20,1');
        Route::post('/driver/scheduled-rides/{ride}/release', [ScheduledRideController::class, 'release'])->whereUuid('ride');
    });
    // Safer rides (Phase 19): answer "Is everything OK?", and the chat between passenger and driver.
    Route::middleware(['auth:sanctum', 'role:PASSENGER,DRIVER'])->group(function () {
        Route::post('/ride-checks/{check}/answer', [TripSafetyController::class, 'answer'])->whereUuid('check')->middleware('throttle:20,1');
        Route::get('/bookings/{booking}/messages', [TripSafetyController::class, 'messages'])->whereUuid('booking');
        Route::post('/bookings/{booking}/messages', [TripSafetyController::class, 'send'])->whereUuid('booking')->middleware('throttle:30,1');
        // Phase 39.5: a masked call to the other side of the ride.
        Route::post('/bookings/{booking}/call', [TripSafetyController::class, 'call'])->whereUuid('booking')->middleware('throttle:5,10');
    });
    // Ads in the passenger app (campaigns approved in the portal).
    Route::middleware(['auth:sanctum', 'role:PASSENGER'])->group(function () {
        Route::get('/ads', [AdController::class, 'show'])->middleware('throttle:60,1');
        Route::post('/ads/events', [AdController::class, 'events'])->middleware('throttle:30,1');
    });
    // Announcement banners in both apps (written in the portal).
    Route::middleware(['auth:sanctum', 'role:PASSENGER,DRIVER'])->group(function () {
        Route::get('/announcements', [AnnouncementController::class, 'index']);
        Route::post('/announcements/{announcement}/dismiss', [AnnouncementController::class, 'dismiss'])->whereUuid('announcement');
    });
    // Help center in both apps: requests to iPasada support, answered in the portal.
    Route::prefix('me')->middleware(['auth:sanctum', 'role:PASSENGER,DRIVER'])->group(function () {
        // Phase 42: badges, in both apps.
        Route::get('/achievements', [AchievementController::class, 'index']);
        Route::post('/achievements/seen', [AchievementController::class, 'seen']);
        Route::get('/support-tickets', [SupportTicketController::class, 'index']);
        Route::post('/support-tickets', [SupportTicketController::class, 'store'])->middleware('throttle:10,60');
        Route::post('/support-tickets/{ticket}/rating', [SupportTicketController::class, 'rate'])->whereUuid('ticket')->middleware('throttle:20,60');
    });
    // The rider app's Account tab; not behind driver.approved, so a suspended driver still sees them.
    Route::prefix('driver')->middleware(['auth:sanctum', 'role:DRIVER'])->group(function () {
        Route::get('/ratings', [DriverInsightsController::class, 'ratings']);
        Route::get('/earnings', [DriverInsightsController::class, 'earnings']);
        // Phase 22: the yearly summary, bonuses, and tricycle care.
        Route::get('/earnings/year', [DriverInsightsController::class, 'year']);
        Route::post('/earnings/year/link', [DriverInsightsController::class, 'yearLink'])->middleware('throttle:10,1');
        Route::get('/incentives', [DriverIncentiveController::class, 'index']);
        // Phase 36.5: where rides usually start at this hour.
        Route::get('/demand-hint', DriverDemandHintController::class)->middleware('throttle:30,1');
        Route::get('/vehicle-care', [VehicleCareController::class, 'index']);
        Route::post('/vehicle-care', [VehicleCareController::class, 'store'])->middleware('throttle:30,1');
        Route::put('/vehicle-care/{item}', [VehicleCareController::class, 'update'])->whereUuid('item');
        Route::post('/vehicle-care/{item}/done', [VehicleCareController::class, 'done'])->whereUuid('item');
        Route::delete('/vehicle-care/{item}', [VehicleCareController::class, 'destroy'])->whereUuid('item');
        Route::post('/fuel-logs', [VehicleCareController::class, 'storeFuel'])->middleware('throttle:30,1');
        Route::delete('/fuel-logs/{log}', [VehicleCareController::class, 'destroyFuel'])->whereUuid('log');
        Route::get('/renewals', [DriverRenewalController::class, 'index']);
        Route::get('/conduct', [DriverConductNoticeController::class, 'index']);
        Route::post('/conduct/{action}/acknowledge', [DriverConductNoticeController::class, 'acknowledge'])->whereUuid('action');
        Route::post('/conduct/reviews/{review}/response', [DriverConductNoticeController::class, 'respond'])->whereUuid('review')->middleware('throttle:10,60');
        Route::post('/renewals', [DriverRenewalController::class, 'store'])->middleware('throttle:20,60');
    });
    // Fare sheet before booking (Task 9.3): prices, peak pricing and payment-upgrade check.
    Route::prefix('passenger/places')->middleware(['auth:sanctum', 'role:PASSENGER'])->group(function () {
        Route::get('/', [PassengerPlacesController::class, 'index']);
        Route::post('/', [PassengerPlacesController::class, 'store'])->middleware('throttle:30,1');
        Route::delete('/{place}', [PassengerPlacesController::class, 'destroy'])->whereUuid('place');
    });
    // Phase 45: Pitaka, the passenger wallet (no cash-out).
    Route::prefix('passenger/pitaka')->middleware(['auth:sanctum', 'role:PASSENGER'])->group(function () {
        Route::get('/', [PitakaController::class, 'show']);
        Route::post('/topup', [PitakaController::class, 'topup'])->middleware('throttle:10,1');
        Route::get('/topups/{topup}', [PitakaController::class, 'topupStatus'])->whereUuid('topup');
    });
    // Rewards (Phase 23): points, vouchers, promo codes and invite codes.
    Route::prefix('passenger/rewards')->middleware(['auth:sanctum', 'role:PASSENGER'])->group(function () {
        Route::get('/', [PassengerRewardController::class, 'index']);
        Route::post('/promo', [PassengerRewardController::class, 'promo'])->middleware('throttle:10,60');
        Route::post('/referral', [PassengerRewardController::class, 'referral'])->middleware('throttle:10,60');
    });
    Route::post('/passenger/fare-estimate', FareEstimateController::class)->middleware(['auth:sanctum', 'role:PASSENGER', 'throttle:30,1']);
    // Phase 35.2: "Tell me when it opens" for a town not open yet.
    Route::post('/passenger/town-waitlist', [TownWaitlistController::class, 'store'])->middleware(['auth:sanctum', 'role:PASSENGER', 'throttle:10,1']);
    Route::delete('/passenger/town-waitlist', [TownWaitlistController::class, 'destroy'])->middleware(['auth:sanctum', 'role:PASSENGER', 'throttle:10,1']);
    Route::prefix('driver/offers/{offer}')->middleware(['auth:sanctum', 'role:DRIVER', 'driver.approved'])->whereUuid('offer')->group(function () {
        Route::post('/accept', [DriverOfferController::class, 'accept']);
        Route::post('/decline', [DriverOfferController::class, 'decline']);
    });
    // The open offer after a missed broadcast or an app restart (Task 9.5).
    Route::get('/driver/offers/current', [DriverOfferController::class, 'current'])->middleware(['auth:sanctum', 'role:DRIVER', 'driver.approved']);

    // Dual-sided SOS and emergency contacts (Task 7.2).
    Route::middleware(['auth:sanctum', 'role:PASSENGER,DRIVER'])->group(function () {
        Route::post('/sos', [SosController::class, 'trigger'])->middleware('throttle:10,1');
        // The in-trip SOS slider (Task 9.4); same as /sos with this trip.
        Route::post('/trips/{trip}/sos', [SosController::class, 'triggerForTrip'])->whereUuid('trip')->middleware('throttle:10,1');
        Route::get('/me/emergency-contacts', [SosController::class, 'contacts']);
        // Phase 35.3: the town's hotline for the Safety and Help screens.
        Route::get('/me/town', MyTownController::class)->middleware('throttle:30,1');
        Route::post('/me/emergency-contacts', [SosController::class, 'addContact']);
        Route::delete('/me/emergency-contacts/{contact}', [SosController::class, 'removeContact'])->whereUuid('contact');
    });

    // Live GPS telemetry (Task 7.1): one fix every few seconds, so a generous per-driver limit.
    Route::post('/driver/location', [DriverLocationController::class, 'store'])
        ->middleware(['auth:sanctum', 'role:DRIVER', 'driver.approved', 'throttle:120,1']);

    // Trip execution and boarding PIN handshake (Task 6.3).
    Route::prefix('driver')->middleware(['auth:sanctum', 'role:DRIVER', 'driver.approved'])->group(function () {
        Route::get('/trips', [DriverTripHistoryController::class, 'index']);
        Route::get('/trips/current', [DriverTripHistoryController::class, 'current']);
        Route::post('/trips/{trip}/arrive', [TripExecutionController::class, 'arrive'])->whereUuid('trip');
        Route::post('/trips/{trip}/complete', [TripExecutionController::class, 'complete'])->whereUuid('trip');
        Route::post('/bookings/{booking}/pickup', [TripExecutionController::class, 'pickup'])->whereUuid('booking')->middleware('throttle:30,1');
        Route::post('/bookings/{booking}/errand-pickup', [TripExecutionController::class, 'errandPickup'])->whereUuid('booking')->middleware('throttle:30,1');
        Route::post('/bookings/{booking}/dropoff', [TripExecutionController::class, 'dropoff'])->whereUuid('booking');
        Route::get('/bookings/{booking}/fare-limit', [TripExecutionController::class, 'fareLimit'])->whereUuid('booking');
        Route::post('/bookings/{booking}/no-show', [TripExecutionController::class, 'noShow'])->whereUuid('booking');
    });

    // Gate 5: TODA president vetting (Task 3.3).
    Route::prefix('toda/drivers')->middleware(['auth:sanctum', 'role:TODA_PRESIDENT', 'toda.scope'])->group(function () {
        Route::get('/pending', [TodaPresidentController::class, 'pending']);
        Route::post('/{driver}/endorse', [TodaPresidentController::class, 'endorse'])->whereUuid('driver');
        Route::post('/{driver}/reject', [TodaPresidentController::class, 'reject'])->whereUuid('driver');
        Route::post('/{driver}/wallet-credit', [TodaPresidentController::class, 'walletCredit'])->whereUuid('driver')->middleware('throttle:20,1');
    });

    // Rider app Account extras: lost items in the driver's tricycle, and the app language.
    Route::prefix('driver')->middleware(['auth:sanctum', 'role:DRIVER'])->group(function () {
        Route::get('/lost-items', [DriverAccountController::class, 'lostItems']);
        Route::get('/preferences', [DriverAccountController::class, 'preferences']);
        Route::patch('/preferences', [DriverAccountController::class, 'updatePreferences'])->middleware('throttle:30,1');
    });
    // Driver credit wallet (Task 6.5). Not behind driver.approved: a suspended driver may still top up.
    Route::prefix('driver/wallet')->middleware(['auth:sanctum', 'role:DRIVER'])->group(function () {
        Route::get('/', [DriverWalletController::class, 'show']);
        Route::post('/topup', [DriverWalletController::class, 'topUp'])->middleware('throttle:10,1');
    });

    // Phase 45.8: weekly cash payouts. A suspended driver is still owed theirs.
    Route::prefix('driver/payouts')->middleware(['auth:sanctum', 'role:DRIVER'])->group(function () {
        Route::get('/', [DriverPayoutController::class, 'index']);
        Route::post('/{line}/confirm', [DriverPayoutController::class, 'confirm'])->whereUuid('line')->middleware('throttle:20,1');
        Route::post('/{line}/dispute', [DriverPayoutController::class, 'dispute'])->whereUuid('line')->middleware('throttle:20,1');
    });

    // GCash / Maya webhooks (Task 6.5): public, authenticated by the HMAC signature.
    // In-app updates (Task 9.7): the version check works signed out; the webhook is HMAC-signed.
    Route::get('/app/version-check', [AppReleaseController::class, 'versionCheck'])->middleware('throttle:60,1');
    // Phase 44: seasonal looks; the same for everyone in a town, so no sign-in.
    Route::get('/app/season', SeasonController::class)->middleware('throttle:60,1');
    Route::post('/webhooks/github-release', [AppReleaseController::class, 'githubWebhook'])->middleware('throttle:30,1');

    Route::post('/payments/webhook/{provider}', [PaymentWebhookController::class, 'handle'])->middleware('throttle:120,1');
    // Phase 33.2: PayMongo / Xendit webhooks, checked by the gateway's own signature.
    Route::post('/payments/gateway/{gateway}/webhook', GatewayWebhookController::class)->middleware('throttle:240,1');

    // Gate 6: admin final approval and 5-minute document links (Task 3.4).
    Route::prefix('admin/drivers')->middleware(['auth:sanctum', 'role:SUPER_ADMIN,ADMIN'])->group(function () {
        Route::get('/', [AdminDriverApprovalController::class, 'index']);
        Route::get('/{driver}', [AdminDriverApprovalController::class, 'show'])->whereUuid('driver');
        Route::get('/{driver}/documents/{document}', [AdminDriverApprovalController::class, 'document'])->whereUuid(['driver', 'document']);
        Route::post('/{driver}/approve', [AdminDriverApprovalController::class, 'approve'])->whereUuid('driver');
        Route::post('/{driver}/reject', [AdminDriverApprovalController::class, 'reject'])->whereUuid('driver');
    });

    // eKYC: each attempt is a paid vendor call, so 5 per hour per user.
    Route::prefix('kyc')->middleware(['auth:sanctum', 'role:PASSENGER,DRIVER'])->group(function () {
        Route::post('/verify', [KycController::class, 'verify'])->middleware('throttle:5,60');
        Route::get('/status', [KycController::class, 'status']);
    });
});
