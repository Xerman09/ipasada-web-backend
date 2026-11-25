<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DriverOnboardingController;
use App\Http\Controllers\Api\V1\KycController;
use App\Http\Controllers\Api\V1\TodaPresidentController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Connectivity check for the mobile app.
    Route::get('/ping', fn () => [
        'app' => 'iTrike',
        'status' => 'ok',
        'time' => now()->toIso8601String(),
    ]);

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

    // Gate 5: TODA president vetting (Task 3.3).
    Route::prefix('toda/drivers')->middleware(['auth:sanctum', 'role:TODA_PRESIDENT', 'toda.scope'])->group(function () {
        Route::get('/pending', [TodaPresidentController::class, 'pending']);
        Route::post('/{driver}/endorse', [TodaPresidentController::class, 'endorse'])->whereUuid('driver');
        Route::post('/{driver}/reject', [TodaPresidentController::class, 'reject'])->whereUuid('driver');
    });

    // eKYC: each attempt is a paid vendor call, so 5 per hour per user.
    Route::prefix('kyc')->middleware(['auth:sanctum', 'role:PASSENGER,DRIVER'])->group(function () {
        Route::post('/verify', [KycController::class, 'verify'])->middleware('throttle:5,60');
        Route::get('/status', [KycController::class, 'status']);
    });
});
