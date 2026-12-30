<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\Api\Auth\LoginRequest;
use App\Services\User\UserAuthenticationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A class defines the login controller's actions
 */
class LoginController extends BaseApiController
{
    /**
     * Login and generate token
     */
    public function __invoke(LoginRequest $request): JsonResponse
    {
        $credentials = request(['email', 'password']);

        // Password check on the session guard (API requests use the token guard by default).
        if (!Auth::guard('web')->attempt($credentials)) {
            return $this->jsonError(
                message: __('Unauthorized, Incorrect email or password'),
                code: Response::HTTP_UNAUTHORIZED
            );
        }

        $user = Auth::guard('web')->user();

        // A deleted account never signs in again (the email frees up after
        // the grace period, when the personal data is wiped).
        if ($user->account_deleted_at) {
            return $this->jsonError(
                message: __('This account has been deleted'),
                code: Response::HTTP_FORBIDDEN
            );
        }

        if (!$user->active) {
            return $this->jsonError(
                message: __('The account is not active, Contact support to enable your account. '),
                code: Response::HTTP_FORBIDDEN
            );
        }

        $user->update([
            'last_login_at' => now(),
            'fcm_token' => $request->fcm_token ?? $user->fcm_token
        ]);
        $userToken = UserAuthenticationService::getToken($user);

        return $this->jsonSuccess($userToken);
    }
}
