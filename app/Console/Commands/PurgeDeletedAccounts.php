<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\User\AccountDeletionService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Wipes the personal data of accounts deleted more than the grace period ago
 * (scheduled daily). Orders, payments and reviews stay, without personal data.
 */
class PurgeDeletedAccounts extends Command
{
    protected $signature = 'users:purge-deleted';

    protected $description = 'Wipe personal data of accounts deleted more than 30 days ago';

    public function handle(AccountDeletionService $service): int
    {
        $users = User::query()
            ->whereNotNull('account_deleted_at')
            ->whereNull('personal_data_purged_at')
            ->where('account_deleted_at', '<=', now()->subDays(AccountDeletionService::GRACE_DAYS))
            ->get();

        foreach ($users as $user) {
            try {
                $service->purge($user);
                $this->info('Purged user #' . $user->getAttribute('id'));
            } catch (Throwable $exception) {
                report($exception);
                $this->error('Failed user #' . $user->getAttribute('id') . ': ' . $exception->getMessage());
            }
        }

        $this->info($users->count() . ' account(s) processed.');

        return self::SUCCESS;
    }
}
