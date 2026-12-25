<?php

namespace App\Services\User;

use App\Exceptions\OtpException;
use App\Models\User;
use App\Notifications\VerifyEmail\VerifyEmailOtpNotification;
use App\Services\EmailVerification\EmailVerificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Changing the account email: the new address gets a code, and the email
 * only changes once that code is confirmed. Until then the current email
 * stays in use (login, notifications) and the new one is `pending_email`.
 * Same rules as the other email codes (10 min, 60 s between sends, 5 tries).
 */
class EmailChangeService
{
    /**
     * @return array{pending_email: string, otp_expires_in: int, resend_after: int}
     *
     * @throws OtpException when a code was sent moments ago
     */
    public function request(User $user, string $newEmail): array
    {
        $newEmail = mb_strtolower(trim($newEmail));

        // Asking again for the same address is a resend (wait applies).
        if ($user->getAttribute('pending_email') === $newEmail) {
            $this->ensureCanResend($user);
        }

        // Another address needs no wait (typo), but the number of codes is limited.
        $key = 'email-change:' . $user->getKey();
        if (RateLimiter::tooManyAttempts($key, 6)) {
            throw OtpException::resendWait(RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 3600);

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $user->forceFill([
            'pending_email' => $newEmail,
            'pending_email_otp_hash' => Hash::make($otp),
            'pending_email_otp_expires_at' => now()->addMinutes(EmailVerificationService::OTP_MINUTES),
            'pending_email_otp_sent_at' => now(),
            'pending_email_otp_attempts' => 0,
        ])->save();

        Notification::route('mail', $newEmail)->notify(new VerifyEmailOtpNotification($otp));

        return ['pending_email' => $newEmail] + EmailVerificationService::codeInfo();
    }

    /**
     * @throws OtpException
     */
    public function resend(User $user): array
    {
        $pending = $user->getAttribute('pending_email');
        if (!$pending) {
            throw new OtpException(__('There is no email change waiting for confirmation'), 'email_change_not_found', 404);
        }

        $this->ensureCanResend($user);

        return $this->request($user->fresh(), $pending);
    }

    /**
     * Confirm the code: the new email replaces the old one.
     *
     * @throws OtpException
     */
    public function confirm(User $user, string $otp): User
    {
        $pending = $user->getAttribute('pending_email');
        if (!$pending) {
            throw new OtpException(__('There is no email change waiting for confirmation'), 'email_change_not_found', 404);
        }

        $expiresAt = $user->getAttribute('pending_email_otp_expires_at');
        if (!$expiresAt || Carbon::parse($expiresAt)->isPast()) {
            throw OtpException::expired();
        }

        $attempts = (int) $user->getAttribute('pending_email_otp_attempts');
        if ($attempts >= EmailVerificationService::MAX_ATTEMPTS) {
            throw OtpException::tooManyAttempts();
        }

        if (!Hash::check(trim($otp), (string) $user->getAttribute('pending_email_otp_hash'))) {
            $user->forceFill(['pending_email_otp_attempts' => $attempts + 1])->save();

            throw OtpException::invalid(EmailVerificationService::MAX_ATTEMPTS - $attempts - 1);
        }

        // Someone may have registered this email meanwhile.
        if (User::where('email', $pending)->where('id', '!=', $user->getAttribute('id'))->exists()) {
            $this->cancel($user);

            throw new OtpException(__('Email must be unique'), 'email_taken', 422);
        }

        $user->forceFill([
            'email' => $pending,
            'email_verified_at' => now(),
        ])->save();
        $this->cancel($user);

        return $user;
    }

    public function cancel(User $user): void
    {
        $user->forceFill([
            'pending_email' => null,
            'pending_email_otp_hash' => null,
            'pending_email_otp_expires_at' => null,
            'pending_email_otp_sent_at' => null,
            'pending_email_otp_attempts' => 0,
        ])->save();
    }

    private function ensureCanResend(User $user): void
    {
        $sentAt = $user->getAttribute('pending_email_otp_sent_at');
        if ($sentAt) {
            $wait = EmailVerificationService::RESEND_SECONDS - (int) Carbon::parse($sentAt)->diffInSeconds(now());
            if ($wait > 0) {
                throw OtpException::resendWait($wait);
            }
        }
    }
}
