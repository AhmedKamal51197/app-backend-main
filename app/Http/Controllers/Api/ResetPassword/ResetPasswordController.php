<?php

namespace App\Http\Controllers\Api\ResetPassword;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\Api\ResetPassword\ResetPasswordRequest;
use App\Http\Requests\Api\ResetPassword\SendResetPasswordOtpRequest;
use App\Http\Requests\Api\ResetPassword\VerifyResetPasswordOtpRequest;
use App\Services\EmailVerification\EmailVerificationService;
use App\Models\User;
use App\Exceptions\OtpException;
use Illuminate\Http\JsonResponse;

/**
 * Password reset by email code:
 * send/otp -> verify/otp (checks the code, keeps it) -> reset (uses the code up).
 */
class ResetPasswordController extends BaseApiController
{
    public function __construct(protected EmailVerificationService $service)
    {
    }

    /**
     * Send (or resend) a code; the previous code stops working.
     */
    public function sendOtp(SendResetPasswordOtpRequest $request): JsonResponse
    {
        $user = $this->findUser($request->input('email'));

        if (!$user) {
            return $this->jsonError(__('No user found with this email'));
        }

        try {
            $info = $this->service->sendVerification($user);
        } catch (OtpException $exception) {
            return $this->otpError($exception);
        }

        return $this->jsonSuccess($info, __('OTP sent to your email'));
    }

    /**
     * Check the code before showing the new-password screen (the code stays valid for /reset).
     */
    public function verifyOtp(VerifyResetPasswordOtpRequest $request): JsonResponse
    {
        $user = $this->findUser($request->input('email'));

        if (!$user) {
            return $this->jsonError(__('No user found with this email'));
        }

        try {
            $this->service->verifyOtp($user, (string) $request->input('otp'), false);
        } catch (OtpException $exception) {
            return $this->otpError($exception);
        }

        return $this->jsonSuccess([], __('OTP verified successfully'));
    }

    /**
     * Set the new password; the code is used up.
     */
    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $user = $this->findUser($request->input('email'));

        if (!$user) {
            return $this->jsonError(__('No user found with this email'));
        }

        try {
            $this->service->verifyOtp($user, (string) $request->input('otp'));
        } catch (OtpException $exception) {
            return $this->otpError($exception);
        }

        $user->forceFill([
            'password' => bcrypt($request->input('password')),
            // The code reached this inbox, so the email is confirmed too.
            'email_verified_at' => $user->getAttribute('email_verified_at') ?? now(),
        ])->save();
        // sign out every session opened with the old password
        $user->tokens()->delete();

        return $this->jsonSuccess([], __('Password reset successfully'));
    }

    private function findUser(?string $email): ?User
    {
        return User::query()
            ->where('email', $email)
            ->whereNull('account_deleted_at')
            ->first();
    }

    private function otpError(OtpException $exception): JsonResponse
    {
        return $this->jsonErrorWithData($exception->getMessage(), $exception->data(), $exception->getCode());
    }
}
