<?php

namespace App\Services\EmailVerification;

use App\Exceptions\OtpException;
use App\Models\User;
use App\Notifications\VerifyEmail\VerifyEmailOtpNotification;
use Illuminate\Support\Carbon;

/**
 * Email codes (OTP) for an existing user: email verification and password reset.
 *
 * - A code is valid for OTP_MINUTES.
 * - Sending a code replaces the previous one (the old code stops working).
 * - A new code can be sent RESEND_SECONDS after the last one.
 * - MAX_ATTEMPTS wrong codes, then a new code must be requested.
 */
class EmailVerificationService
{
    public const OTP_MINUTES = 10;

    public const RESEND_SECONDS = 60;

    public const MAX_ATTEMPTS = 5;

    /**
     * Send a new code (the previous one stops working).
     *
     * @return array{otp_expires_in: int, resend_after: int}
     *
     * @throws OtpException when the last code was sent less than RESEND_SECONDS ago
     */
    public function sendVerification(User $user): array
    {
        $sentAt = $user->getAttribute('email_verification_otp_sent_at');
        if ($sentAt) {
            $wait = self::RESEND_SECONDS - (int) Carbon::parse($sentAt)->diffInSeconds(now());
            if ($wait > 0) {
                throw OtpException::resendWait($wait);
            }
        }

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $user->forceFill([
            'email_verification_otp' => $otp,
            'email_verification_otp_expires_at' => now()->addMinutes(self::OTP_MINUTES),
            'email_verification_otp_sent_at' => now(),
            'email_verification_otp_attempts' => 0,
        ])->save();

        $user->notify(new VerifyEmailOtpNotification($otp));

        return self::codeInfo();
    }

    /**
     * Check a code. With $consume the code is used up (cannot be used again).
     *
     * @throws OtpException
     */
    public function verifyOtp(User $user, string $otp, bool $consume = true): void
    {
        $current = $user->getAttribute('email_verification_otp');
        $expiresAt = $user->getAttribute('email_verification_otp_expires_at');

        if (!$current || !$expiresAt || Carbon::parse($expiresAt)->isPast()) {
            throw OtpException::expired();
        }

        $attempts = (int) $user->getAttribute('email_verification_otp_attempts');
        if ($attempts >= self::MAX_ATTEMPTS) {
            throw OtpException::tooManyAttempts();
        }

        if (!hash_equals((string) $current, trim($otp))) {
            $user->forceFill(['email_verification_otp_attempts' => $attempts + 1])->save();

            throw OtpException::invalid(self::MAX_ATTEMPTS - $attempts - 1);
        }

        if ($consume) {
            $this->clear($user);
        }
    }

    public function clear(User $user): void
    {
        $user->forceFill([
            'email_verification_otp' => null,
            'email_verification_otp_expires_at' => null,
            'email_verification_otp_attempts' => 0,
        ])->save();
    }

    public static function codeInfo(): array
    {
        return [
            'otp_expires_in' => self::OTP_MINUTES * 60,
            'resend_after' => self::RESEND_SECONDS,
        ];
    }
}
