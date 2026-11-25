<?php

use App\Http\Controllers\Api\V1\AppLoginController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Connectivity check for the mobile app.
    Route::get('/ping', fn () => [
        'app' => 'iTrike',
        'status' => 'ok',
        'time' => now()->toIso8601String(),
    ]);

    // Rider and passenger app sign-in (Sanctum token).
    Route::post('/auth/login', [AppLoginController::class, 'store']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [AppLoginController::class, 'destroy']);
        Route::get('/user', fn (Request $request) => $request->user());
    });
});
