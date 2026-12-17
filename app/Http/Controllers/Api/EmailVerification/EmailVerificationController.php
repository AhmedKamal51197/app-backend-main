<?php

namespace App\Http\Controllers\Api\EmailVerification;

use App\Exceptions\OtpException;
use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\Api\EmailVerification\VerifyEmailVerificationRequest;
use App\Services\EmailVerification\EmailVerificationService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;

/**
 * A class defines the email verification controller
 */
class EmailVerificationController extends BaseApiController
{
    public function __construct(protected EmailVerificationService $service)
    {
    }

    /**
     * Verify the logged-in user's email with the emailed code.
     */
    public function verify(VerifyEmailVerificationRequest $request): JsonResponse
    {
        $user = request()->user();

        if ($user->getAttribute('email_verified_at')) {
            return $this->jsonError(__('Email is already verified'));
        }

        try {
            $this->service->verifyOtp($user, (string) $request->input('otp'));
        } catch (OtpException $exception) {
            return $this->jsonErrorWithData($exception->getMessage(), $exception->data(), $exception->getCode());
        }

        $user->forceFill(['email_verified_at' => now()])->save();

        return $this->jsonSuccess([], __('Email verified successfully'));
    }

    /**
     * Send (or resend) a code; the previous code stops working.
     */
    public function send(): JsonResponse
    {
        $user = request()->user();

        if ($user->getAttribute('email_verified_at')) {
            return $this->jsonError(__('Email is already verified'));
        }

        try {
            $info = $this->service->sendVerification($user);
        } catch (OtpException $exception) {
            return $this->jsonErrorWithData($exception->getMessage(), $exception->data(), $exception->getCode());
        }

        return $this->jsonSuccess($info, __('OTP generated and Email sent successfully'));
    }
}
