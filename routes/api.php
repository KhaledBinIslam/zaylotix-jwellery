<?php

use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\Route;

// Sanctum token API for a future mobile/PWA wrapper. Authentication only for now — the jewellery
// module endpoints are added to this group as each module is built and tested for the API.

Route::post('login', [AuthController::class, 'login'])->middleware('throttle:20,1');

Route::middleware(['auth:sanctum', 'api.subscription'])->group(function () {
    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);
});
