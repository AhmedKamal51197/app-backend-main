<?php

namespace App\Console\Commands;

use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Notification\UserNotifier;
use Illuminate\Console\Command;

/**
 * Retry push/email deliveries that failed for a transient reason (network, SMTP,
 * FCM unavailable). Only the failed channel/target is retried; invalid device
 * tokens are not retried.
 */
class RetryFailedNotifications extends Command
{
    protected $signature = 'notifications:retry-failed {--max-attempts=6} {--hours=24}';

    protected $description = 'Retry failed push and email notification deliveries';

    public function handle(): int
    {
        $deliveries = NotificationDelivery::query()
            ->where('status', NotificationDelivery::STATUS_FAILED)
            ->whereIn('channel', ['push', 'mail'])
            ->where('attempts', '<', (int) $this->option('max-attempts'))
            ->where('created_at', '>=', now()->subHours((int) $this->option('hours')))
            ->where(fn ($q) => $q->whereNull('error')->orWhere('error', 'not like', 'invalid token%'))
            ->orderBy('id')
            ->limit(200)
            ->get();

        $sent = 0;
        foreach ($deliveries as $delivery) {
            $user = User::find($delivery->user_id);
            if (!$user || !$delivery->payload) {
                continue;
            }

            if ($delivery->channel === 'push') {
                UserNotifier::attemptPush($delivery, $user, $delivery->target, $delivery->payload, 1);
            } else {
                UserNotifier::attemptMail($delivery, $delivery->target, $delivery->payload, 1);
            }

            $sent += $delivery->fresh()->status === NotificationDelivery::STATUS_SENT ? 1 : 0;
        }

        $this->info("Retried {$deliveries->count()} deliveries, {$sent} sent.");

        return self::SUCCESS;
    }
}
