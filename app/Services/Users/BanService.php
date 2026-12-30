<?php

namespace App\Services\Users;

use App\Enums\BanDurationEnum;
use App\Enums\ProjectStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\Project;
use App\Models\User;
use App\Services\Notification\UserNotifier;
use Exception;
use Illuminate\Support\Facades\DB;

/**
 * Bans: the account signs in, finishes its active orders and uses its wallet, but starts nothing new
 * (see the "not-banned" middleware) and its services are not shown. It ends by itself.
 */
class BanService
{
    /**
     * @throws Exception
     */
    public function ban(User $user, BanDurationEnum $duration): User
    {
        if ($user->roles()->where('allowed_user', false)->exists()) {
            throw new Exception(__('A dashboard account cannot be banned, disable it instead'));
        }

        DB::transaction(function () use ($user, $duration) {
            $now = now();
            $user->update([
                'ban_duration' => $duration->value,
                'banned_at' => $now,
                'ban_expires_at' => $duration->expiresAt($now),
            ]);

            $this->cancelOpenProjects($user);

            UserNotifier::send($user, 'user_banned',
                ['duration' => $duration->label($user->notificationLocale())], [],
                'user_banned:'.$user->uuid.':'.$now->timestamp);
        });

        return $user;
    }

    public function unban(User $user): User
    {
        $wasBanned = $user->isBanned();
        $user->update(['ban_duration' => null, 'banned_at' => null, 'ban_expires_at' => null]);

        if ($wasBanned) {
            UserNotifier::send($user, 'user_unbanned', [], [], 'user_unbanned:'.$user->uuid.':'.now()->timestamp);
        }

        return $user;
    }

    /** Projects where nobody is hired (not paid). The paid ones go on. */
    private function cancelOpenProjects(User $user): void
    {
        Project::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [ProjectStatusEnum::PENDING->value, ProjectStatusEnum::CANCEL_PENDING->value])
            ->whereDoesntHave('orders')
            ->lockForUpdate()
            ->get()
            ->each(function (Project $project) {
                $project->update([
                    'status' => ProjectStatusEnum::CANCELLED->value,
                    // seen by the freelancers who applied: the ban itself stays private
                    'cancellation_reason' => __('Cancelled by the admin', [], 'ar'),
                    'cancelled_at' => now(),
                ]);
                $project->selectedProposal?->update(['status' => ProposalStatusEnum::CANCELLED->value]);
            });
    }
}
