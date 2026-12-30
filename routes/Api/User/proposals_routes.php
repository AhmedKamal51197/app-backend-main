<?php

use App\Http\Controllers\Api\Project\ProjectController;
use App\Http\Controllers\Api\Proposal\ProposalController;
use Illuminate\Support\Facades\Route;

Route::prefix('proposals')->middleware('auth:api')->group(function () {
    Route::get('/', [ProposalController::class, 'index']);
    Route::get('/counts', [ProposalController::class, 'counts']);
    Route::post('/add', [ProposalController::class, 'store'])->middleware('not-banned');
    Route::prefix('{proposal}')->group(function () {
        Route::get('/', [ProposalController::class, 'show']);
        Route::post('/edit', [ProposalController::class, 'edit']);
    });
});
