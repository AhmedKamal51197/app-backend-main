<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An email-code (OTP) problem the app can act on.
 *
 * `reason` is a stable code for the app:
 *   otp_expired           the code expired (or none is active) -> request a new one
 *   otp_invalid           wrong code
 *   otp_too_many_attempts too many wrong codes -> request a new one
 *   otp_resend_wait       a code was sent moments ago -> wait `resend_after` seconds
 *   registration_not_found no pending sign-up for this email -> start again
 */
class OtpException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reason,
        int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($message, $status);
    }

    public function data(): array
    {
        return ['reason' => $this->reason] + $this->extra;
    }

    public static function expired(): self
    {
        return new self(__('The code has expired, please request a new code'), 'otp_expired', 422);
    }

    public static function invalid(int $attemptsLeft): self
    {
        return new self(__('OTP is not valid'), 'otp_invalid', 422, ['attempts_left' => max($attemptsLeft, 0)]);
    }

    public static function tooManyAttempts(): self
    {
        return new self(__('Too many wrong attempts, please request a new code'), 'otp_too_many_attempts', 429);
    }

    public static function resendWait(int $seconds): self
    {
        return new self(
            __('Please wait :seconds seconds before requesting a new code', ['seconds' => $seconds]),
            'otp_resend_wait',
            429,
            ['resend_after' => $seconds],
        );
    }
}
