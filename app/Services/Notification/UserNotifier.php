<?php

namespace App\Services\Notification;

use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\ApnsConfig;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification as FcmNotification;
use Throwable;

/**
 * Sends a user notification through three independent channels:
 *
 *  1. in-app  – a row in `notifications` (what GET /api/v1/user/notifications returns)
 *  2. push    – FCM, one message per registered device
 *  3. email   – localized email to the account address
 *
 * Rules:
 *  - Nothing is sent until the surrounding DB transaction commits (rolled back = nothing sent).
 *  - The in-app row is written first and synchronously; push and email run after the
 *    HTTP response is sent, so they never slow the request down or block the in-app row.
 *  - One event_key per recipient: the same event is never stored or delivered twice.
 *  - Every channel outcome is recorded in `notification_deliveries`; failed push/email
 *    are retried on that channel only (inline, then by notifications:retry-failed).
 */
class UserNotifier
{
    private const INLINE_ATTEMPTS = 3;

    /** @var array<int, array{0: Notification, 1: User, 2: array}> */
    private static array $queue = [];

    private static bool $flushRegistered = false;

    /**
     * @param User|null $user recipient
     * @param string $type an event from NotificationCatalog
     * @param array $vars placeholders for the texts (project, order, amount, name, reason, ...)
     * @param array $data routing data for the app (project_id, order_id, ...) - uuids
     * @param string|null $eventKey unique key of this event; a repeated key is ignored
     * @param bool $important
     */
    public static function send(?User $user, string $type, array $vars = [], array $data = [], ?string $eventKey = null, bool $important = true): void
    {
        if (!$user || $user->trashed()) {
            return;
        }

        $eventKey = $eventKey ?: $type . ':' . Str::uuid();

        try {
            DB::afterCommit(function () use ($user, $type, $vars, $data, $eventKey, $important) {
                self::deliver($user, $type, $vars, $data, $eventKey, $important);
            });
        } catch (Throwable $exception) {
            Log::error('UserNotifier: could not schedule notification', ['type' => $type, 'error' => $exception->getMessage()]);
        }
    }

    private static function deliver(User $user, string $type, array $vars, array $data, string $eventKey, bool $important): void
    {
        try {
            $content = NotificationCatalog::render($type, $user->notificationLocale(), $vars);

            $data = array_filter(array_map(
                fn ($value) => $value === null ? null : (string) $value,
                $data
            ), fn ($value) => $value !== null && $value !== '');

            try {
                $notification = Notification::create([
                    'user_id' => $user->getAttribute('id'),
                    'title' => $content['title'],
                    'body' => $content['body'],
                    'important' => $important,
                    'reference' => $content['reference']->value,
                    'reference_id' => $data[self::primaryKey($data)] ?? '',
                    'type' => $type,
                    'data' => $data,
                    'event_key' => $eventKey,
                ]);
            } catch (QueryException $exception) {
                if (self::isDuplicate($exception)) {
                    return; // this event was already delivered to this user
                }
                throw $exception;
            }

            $payload = [
                'title' => $content['title'],
                'body' => $content['body'],
                'data' => array_merge($data, [
                    'notification_id' => (string) $notification->getAttribute('uuid'),
                    'type' => $type,
                    'role' => $content['role'],
                    'reference' => $content['reference']->value,
                    'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                ]),
                'locale' => $user->notificationLocale(),
            ];

            self::record($notification, $user, 'database', 'inbox', NotificationDelivery::STATUS_SENT, $payload, 1);

            self::$queue[] = [$notification, $user, $payload];
            self::registerFlush();
        } catch (Throwable $exception) {
            Log::error('UserNotifier: in-app notification failed', ['type' => $type, 'user' => $user->getAttribute('id'), 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Push and email are sent after the response (PHP-FPM) or at the end of the command.
     */
    private static function registerFlush(): void
    {
        if (self::$flushRegistered) {
            return;
        }
        self::$flushRegistered = true;

        app()->terminating(function () {
            self::flush();
        });
    }

    /**
     * Send every queued push/email now. Safe to call more than once.
     */
    public static function flush(): void
    {
        while ($item = array_shift(self::$queue)) {
            [$notification, $user, $payload] = $item;
            self::sendPush($notification, $user, $payload);
            self::sendMail($notification, $user, $payload);
        }
        self::$flushRegistered = false;
    }

    // ---------------------------------------------------------------- push

    private static function sendPush(Notification $notification, User $user, array $payload): void
    {
        try {
            $tokens = $user->pushTokens();
            if (!$tokens) {
                self::record($notification, $user, 'push', '', NotificationDelivery::STATUS_SKIPPED, $payload, 0, 'No registered device');

                return;
            }

            foreach ($tokens as $token) {
                $delivery = self::record($notification, $user, 'push', $token, NotificationDelivery::STATUS_PENDING, $payload);
                if ($delivery) {
                    self::attemptPush($delivery, $user, $token, $payload);
                }
            }
        } catch (Throwable $exception) {
            Log::error('UserNotifier: push failed', ['error' => $exception->getMessage()]);
        }
    }

    public static function attemptPush(NotificationDelivery $delivery, User $user, string $token, array $payload, int $maxAttempts = self::INLINE_ATTEMPTS): void
    {
        for ($i = 0; $i < $maxAttempts; $i++) {
            $delivery->increment('attempts');
            try {
                $message = CloudMessage::withTarget('token', $token)
                    ->withNotification(FcmNotification::create($payload['title'], $payload['body']))
                    ->withData($payload['data'])
                    ->withAndroidConfig(AndroidConfig::fromArray([
                        'priority' => 'high',
                        'notification' => ['sound' => 'default'],
                    ]))
                    ->withApnsConfig(ApnsConfig::fromArray([
                        'headers' => ['apns-priority' => '10'],
                        'payload' => ['aps' => ['sound' => 'default', 'badge' => self::unreadCount($user)]],
                    ]));

                app('firebase.messaging')->send($message);

                $delivery->update(['status' => NotificationDelivery::STATUS_SENT, 'error' => null, 'sent_at' => now()]);

                return;
            } catch (NotFound|InvalidMessage $exception) {
                // the token is no longer valid (app uninstalled / logged out): drop it, no retry
                $delivery->update(['status' => NotificationDelivery::STATUS_FAILED, 'error' => 'invalid token: ' . Str::limit($exception->getMessage(), 500)]);
                UserDevice::query()->where('token', $token)->delete();
                if ($user->fcm_token === $token) {
                    $user->forceFill(['fcm_token' => null])->saveQuietly();
                }

                return;
            } catch (Throwable $exception) {
                $delivery->update(['status' => NotificationDelivery::STATUS_FAILED, 'error' => Str::limit(get_class($exception) . ': ' . $exception->getMessage(), 1000)]);
                if ($i + 1 < $maxAttempts) {
                    usleep(500000 * ($i + 1));
                }
            }
        }
    }

    // ---------------------------------------------------------------- email

    private static function sendMail(Notification $notification, User $user, array $payload): void
    {
        try {
            $email = trim((string) $user->getAttribute('email'));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                self::record($notification, $user, 'mail', '', NotificationDelivery::STATUS_SKIPPED, $payload, 0, 'No valid email address');

                return;
            }

            $delivery = self::record($notification, $user, 'mail', $email, NotificationDelivery::STATUS_PENDING, $payload);
            if ($delivery) {
                self::attemptMail($delivery, $email, $payload);
            }
        } catch (Throwable $exception) {
            Log::error('UserNotifier: mail failed', ['error' => $exception->getMessage()]);
        }
    }

    public static function attemptMail(NotificationDelivery $delivery, string $email, array $payload, int $maxAttempts = self::INLINE_ATTEMPTS): void
    {
        $locale = $payload['locale'] ?? 'ar';

        for ($i = 0; $i < $maxAttempts; $i++) {
            $delivery->increment('attempts');
            try {
                Mail::send('team', [
                    'title' => $payload['title'],
                    'description' => $payload['body'],
                    'url' => 'https://moawen.sa',
                    'button_title' => NotificationCatalog::ACTION[$locale] ?? NotificationCatalog::ACTION['ar'],
                    'lang' => $locale,
                    'dir' => $locale === 'ar' ? 'rtl' : 'ltr',
                ], function ($message) use ($email, $payload) {
                    $message->to($email)->subject($payload['title']);
                });

                $delivery->update(['status' => NotificationDelivery::STATUS_SENT, 'error' => null, 'sent_at' => now()]);

                return;
            } catch (Throwable $exception) {
                $delivery->update(['status' => NotificationDelivery::STATUS_FAILED, 'error' => Str::limit(get_class($exception) . ': ' . $exception->getMessage(), 1000)]);
                if ($i + 1 < $maxAttempts) {
                    usleep(1000000 * ($i + 1));
                }
            }
        }
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Create the delivery row; returns null if this event/user/channel/target already has one.
     */
    private static function record(Notification $notification, User $user, string $channel, string $target, string $status, array $payload, int $attempts = 0, ?string $error = null): ?NotificationDelivery
    {
        try {
            return NotificationDelivery::create([
                'notification_id' => $notification->getAttribute('id'),
                'user_id' => $user->getAttribute('id'),
                'type' => $notification->getAttribute('type'),
                'event_key' => $notification->getAttribute('event_key'),
                'channel' => $channel,
                'target' => $target,
                'status' => $status,
                'attempts' => $attempts,
                'error' => $error,
                'payload' => $payload,
                'sent_at' => $status === NotificationDelivery::STATUS_SENT ? now() : null,
            ]);
        } catch (QueryException $exception) {
            if (self::isDuplicate($exception)) {
                return null;
            }
            throw $exception;
        }
    }

    private static function isDuplicate(QueryException $exception): bool
    {
        return in_array($exception->errorInfo[1] ?? null, [1062, 19], true)
            || str_contains($exception->getMessage(), 'Duplicate entry');
    }

    private static function primaryKey(array $data): string
    {
        foreach (['order_id', 'project_id', 'service_id', 'withdrawal_id', 'refund_id', 'report_id', 'kyc_id', 'proposal_id', 'chat_id'] as $key) {
            if (!empty($data[$key])) {
                return $key;
            }
        }

        return '';
    }

    private static function unreadCount(User $user): int
    {
        return Notification::query()->where('user_id', $user->getAttribute('id'))->where('seen', false)->count();
    }
}
