<?php

use App\Http\Controllers\Api\V1\AuthController;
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
});
