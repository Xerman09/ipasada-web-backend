<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Connectivity check for the mobile app.
    Route::get('/ping', fn () => [
        'app' => 'iTrike',
        'status' => 'ok',
        'time' => now()->toIso8601String(),
    ]);

    Route::get('/user', fn (Request $request) => $request->user())->middleware('auth:sanctum');
});
