<?php

use App\Http\Controllers\Api\EmailVerification\EmailVerificationController;
use Illuminate\Support\Facades\Route;

Route::prefix('verify-email')->middleware(['auth:api', 'throttle:20,1,verify-email'])->group(function () {
    Route::post('/send', [EmailVerificationController::class, 'send']);
    Route::post('/verify', [EmailVerificationController::class, 'verify']);
});
