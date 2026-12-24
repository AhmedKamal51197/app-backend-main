<?php

use App\Http\Controllers\Api\Provider\FavoriteProviderController;
use App\Http\Controllers\Api\Provider\ProviderController;
use Illuminate\Support\Facades\Route;

// Favourite freelancers (before {user}, so "favorites" is not read as a user id).
Route::prefix('providers')->middleware('auth:api')->group(function () {
    Route::get('/favorites', [FavoriteProviderController::class, 'index']);
    Route::post('/{user}/toggle-favorite', [FavoriteProviderController::class, 'toggle']);
});

// Public freelancer profile (guest mode); a token is optional.
Route::prefix('providers')->middleware('auth.optional')->group(function () {
    Route::prefix('{user}')->group(function () {
        Route::get('/', [ProviderController::class, 'profile']);
    });
});
