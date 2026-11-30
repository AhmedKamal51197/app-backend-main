<?php

use App\Http\Controllers\Admin\Skill\SkillController;
use Illuminate\Support\Facades\Route;

Route::prefix('skills')->group(callback: function () {
    // Keywords typed by users, waiting for review.
    Route::get('/pending', [SkillController::class, 'pending']);

    Route::prefix('{skill}')->group(function () {
        Route::get('/', [SkillController::class, 'show']);
        Route::post('/edit', [SkillController::class, 'edit']);
        Route::delete('/delete', [SkillController::class, 'delete']);
        Route::post('/approve', [SkillController::class, 'approve']);
        Route::post('/reject', [SkillController::class, 'reject']);
    });
});
