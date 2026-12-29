<?php

use App\Http\Controllers\Api\Dashboard\DashboardController;
use App\Http\Controllers\Api\User\AccountDeletionController;
use App\Http\Controllers\Api\User\EmailChangeController;
use App\Http\Controllers\Api\User\NotificationController;
use App\Http\Controllers\Api\User\PaymentCardController;
use App\Http\Controllers\Api\User\SwitchRoleController;
use App\Http\Controllers\Api\User\UserController;
use App\Http\Controllers\Api\UserCategory\UserCategoryController;
use App\Http\Controllers\Api\UserCertificate\UserCertificateController;
use App\Http\Controllers\Api\UserSkill\UserSkillController;
use App\Http\Controllers\Api\UserStatus\UserStatusController;
use App\Http\Controllers\Api\UserSubCategory\UserSubCategoryController;
use Illuminate\Support\Facades\Route;

Route::prefix('user')->middleware('auth:api')->group(function () {
    // Account deletion by the user (blocked while orders or money are open).
    Route::get('/account/deletion-check', [AccountDeletionController::class, 'check']);
    Route::delete('/account', [AccountDeletionController::class, 'destroy'])->middleware('throttle:5,1,delete-account');

    Route::get('/profile', [UserController::class, 'profile']);
    // Client <-> freelancer with the same account.
    Route::post('/switch-role', SwitchRoleController::class)->middleware('throttle:20,1,switch-role');
    // Notifications: unread badge and read state.
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('/notifications/read', [NotificationController::class, 'markRead']);
    // Push devices (FCM tokens): register after login / token refresh, remove on logout.
    Route::post('/devices', [NotificationController::class, 'registerDevice'])->middleware('throttle:30,1');
    Route::delete('/devices', [NotificationController::class, 'removeDevice']);
    Route::post('/devices/remove', [NotificationController::class, 'removeDevice']);
    // Cards saved at Tap (saved while paying; pay with one by sending card_id to a checkout).
    Route::get('/payment-cards', [PaymentCardController::class, 'index']);
    Route::delete('/payment-cards/{card}', [PaymentCardController::class, 'destroy']);
    Route::post('/payment-cards/{card}/delete', [PaymentCardController::class, 'destroy']);
    // Email change started from edit/profile: confirm the code sent to the new email.
    Route::prefix('email')->middleware('throttle:20,1,change-email')->group(function () {
        Route::post('/confirm', [EmailChangeController::class, 'confirm']);
        Route::post('/resend', [EmailChangeController::class, 'resend']);
        Route::post('/cancel', [EmailChangeController::class, 'cancel']);
    });
    Route::post('/edit/avatar', [UserController::class, 'changeProfilePicture']);
    Route::post('/change/password', [UserController::class, 'editPassword']);
    Route::post('/edit/profile', [UserController::class, 'editProfile']);
    Route::post('/edit/category', [UserController::class, 'editCategory']);
    Route::post('/store/category', [UserCategoryController::class, 'storeUserCategory']);
    Route::post('/store/sub-categories', [UserSubCategoryController::class, 'storeUserSubCategories']);
    Route::post('/store/skills', [UserSkillController::class, 'storeUserSkills']);
    Route::post('/delete/skills', [UserSkillController::class, 'removeUserSkills']);
    Route::post('/delete/sub-categories', [UserSubCategoryController::class, 'removeUserSubCategories']);
    Route::post('/store/certificate', [UserCertificateController::class, 'storeUserCertificate']);
    Route::post('delete/certificate/{certificate}', [UserCertificateController::class, 'removeUserCertificate']);
    Route::post('edit/certificate/{certificate}', [UserCertificateController::class, 'editUserCertificate']);
    Route::post('/wallet/add', [UserController::class, 'storeWallet']);
    Route::get('dashboard', [DashboardController::class, 'analytics']);
    Route::post('change-status', [UserStatusController::class, 'changeStatus']);
});

// Home screen data is public (guest mode); a token is optional.
Route::get('user/home', [UserController::class, 'home'])->middleware('auth.optional');

// Notifications screen opens for guests too (empty list without a token).
Route::get('user/notifications', [UserController::class, 'notifications'])->middleware('auth.optional');
