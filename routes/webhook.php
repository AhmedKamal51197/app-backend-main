<?php

use App\Http\Controllers\Webhook\MyFatoorahWebhookController;
use App\Http\Controllers\Webhook\TapReturnController;
use App\Http\Controllers\Webhook\TapWebhookController;
use Illuminate\Support\Facades\Route;

/**
 * MyFatoorah WebHook
 */
Route::post('myfatoorah', MyFatoorahWebhookController::class);

/**
 * Tap WebHook (authenticated by the hashstring signature) and customer return URL
 */
Route::post('tap', TapWebhookController::class)->middleware('throttle:120,1,tap-webhook')->name('tap.webhook');
// What the client sees after paying (display only: the app asks the API for the real status).
Route::get('payment/result', fn (\Illuminate\Http\Request $request) => view('payment-result', [
    'status' => (string) $request->query('status'),
]))->middleware('throttle:60,1,payment-result')->name('payment.result');

Route::get('tap/return', TapReturnController::class)->middleware('throttle:60,1,tap-return')->name('tap.return');
