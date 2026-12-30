<?php

namespace App\Http;

use App\Http\Middleware\AppLocalMiddleware;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\AuthenticateAdministrator;
use App\Http\Middleware\CheckPermissions;
use App\Http\Middleware\EncryptCookies;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\IsValidInvitationMiddleware;
use App\Http\Middleware\Localization;
use App\Http\Middleware\OptionalApiAuth;
use App\Http\Middleware\PublicContent;
use App\Http\Middleware\PreventRequestsDuringMaintenance;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\Http\Middleware\ActiveMiddleware;
use App\Http\Middleware\TrimStrings;
use App\Http\Middleware\TrustProxies;
use App\Http\Middleware\UserVerifyMobile;
use App\Http\Middleware\ValidateSignature;
use App\Http\Middleware\VerifiedEmailMiddleware;
use App\Http\Middleware\VerifyBopSignature;
use App\Http\Middleware\VerifyCsrfToken;
use Illuminate\Auth\Middleware\AuthenticateWithBasicAuth;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\SetCacheHeaders;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        TrustProxies::class,
        HandleCors::class,
        PreventRequestsDuringMaintenance::class,
        ValidatePostSize::class,
        TrimStrings::class,
        ConvertEmptyStringsToNull::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            VerifyCsrfToken::class,
            SubstituteBindings::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ],

        'api' => [
            \App\Http\Middleware\UseApiGuard::class,
            EnsureFrontendRequestsAreStateful::class,
            'throttle:api',
            \App\Http\Middleware\CapPageLimit::class,
            SubstituteBindings::class,
            Localization::class,
            AppLocalMiddleware::class,
            \App\Http\Middleware\RememberUserLocale::class,
        ],
    ];

    /**
     * The application's route middleware.
     *
     * These middleware may be assigned to groups or used individually.
     *
     * @var array<string, class-string|string>
     */
    protected $routeMiddleware = [
        'auth' => Authenticate::class,
        'auth.basic' => AuthenticateWithBasicAuth::class,
        'auth.session' => AuthenticateSession::class,
        'cache.headers' => SetCacheHeaders::class,
        'can' => Authorize::class,
        'guest' => RedirectIfAuthenticated::class,
        'password.confirm' => RequirePassword::class,
        'signed' => ValidateSignature::class,
        'throttle' => ThrottleRequests::class,
        'verified-email' => VerifiedEmailMiddleware::class,
        'administrator' => AuthenticateAdministrator::class,
        'valid-invitation' => IsValidInvitationMiddleware::class,
        'verify-bop-signature' => VerifyBopSignature::class,
        'verified-mobile' => UserVerifyMobile::class,
        'active'=> ActiveMiddleware::class,
        'not-banned' => \App\Http\Middleware\NotBannedMiddleware::class,
        'permission' => CheckPermissions::class,
        'public.content' => PublicContent::class,
        'auth.optional' => OptionalApiAuth::class,
        'role' => RoleMiddleware::class,
    ];
}
