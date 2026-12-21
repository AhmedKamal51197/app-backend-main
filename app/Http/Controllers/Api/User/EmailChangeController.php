<?php

namespace App\Http\Controllers\Api\User;

use App\Exceptions\OtpException;
use App\Http\Controllers\Api\BaseApiController;
use App\Http\Resources\Api\User\UserResource;
use App\Services\User\EmailChangeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Confirm, resend or cancel an email change started from edit profile.
 */
class EmailChangeController extends BaseApiController
{
    public function __construct(protected EmailChangeService $service)
    {
    }

    public function confirm(Request $request): JsonResponse
    {
        $request->validate(['otp' => ['required', 'string', 'size:6']]);

        try {
            $user = $this->service->confirm($request->user(), (string) $request->input('otp'));
        } catch (OtpException $exception) {
            return $this->jsonErrorWithData($exception->getMessage(), $exception->data(), $exception->getCode());
        }

        return $this->jsonSuccess(UserResource::make($user->load(['avatar', 'country'])), __('Email changed successfully'));
    }

    public function resend(Request $request): JsonResponse
    {
        try {
            $info = $this->service->resend($request->user());
        } catch (OtpException $exception) {
            return $this->jsonErrorWithData($exception->getMessage(), $exception->data(), $exception->getCode());
        }

        return $this->jsonSuccess($info, __('OTP generated and Email sent successfully'));
    }

    public function cancel(Request $request): JsonResponse
    {
        $this->service->cancel($request->user());

        return $this->jsonSuccess([], __('Email change cancelled'));
    }
}
