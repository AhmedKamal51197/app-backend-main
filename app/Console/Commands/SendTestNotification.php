<?php

namespace App\Console\Commands;

use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Notification\UserNotifier;
use Illuminate\Console\Command;

/**
 * Send a test notification to one user through all three channels and print
 * the outcome of each channel. Example: php artisan notifications:test user@mail.com
 */
class SendTestNotification extends Command
{
    protected $signature = 'notifications:test {user : email, username or id}';

    protected $description = 'Send a test notification (in-app, push, email) to a user and show the result per channel';

    public function handle(): int
    {
        $key = $this->argument('user');
        $user = User::query()->where('email', $key)->orWhere('username', $key)
            ->orWhere(fn ($q) => is_numeric($key) ? $q->where('id', (int) $key) : $q->whereRaw('0 = 1'))
            ->first();

        if (!$user) {
            $this->error('User not found');

            return self::FAILURE;
        }

        $eventKey = 'test:' . now()->format('YmdHis');
        UserNotifier::send($user, 'test', [], [], $eventKey, false);
        UserNotifier::flush();

        $this->table(['channel', 'target', 'status', 'attempts', 'error'],
            NotificationDelivery::query()->where('user_id', $user->id)->where('event_key', $eventKey)->get()
                ->map(fn ($d) => [$d->channel, $d->channel === 'push' ? substr($d->target, 0, 16) . '…' : $d->target, $d->status, $d->attempts, substr((string) $d->error, 0, 120)])
                ->all());

        return self::SUCCESS;
    }
}
