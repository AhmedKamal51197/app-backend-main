<?php

namespace App\Services\User;

use App\Enums\OrderStatusEnum;
use App\Enums\PaymentRequestStatusEnum;
use App\Enums\ProjectStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\RefundRequestStatusEnum;
use App\Enums\UserStatusEnum;
use App\Models\Order;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\RefundRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Account deletion requested by the user.
 *
 * 1. Refused while money or work is still open (see blockers()).
 * 2. On deletion the account closes at once: every session is revoked, login
 *    is refused, and the user's services, works and open projects disappear.
 * 3. After GRACE_DAYS the personal data (name, email, mobile, photo, bank
 *    account) is wiped by `users:purge-deleted`. Orders, payments and reviews
 *    stay for accounting, without personal data. The email can then be used
 *    for a new account.
 */
class AccountDeletionService
{
    public const GRACE_DAYS = 30;

    /** Order states where work or money is still moving. */
    private const OPEN_ORDER_STATUSES = [
        OrderStatusEnum::APPROVAL_PENDING,
        OrderStatusEnum::IN_PROGRESS,
        OrderStatusEnum::REVISION,
        OrderStatusEnum::RELEASE_PENDING,
        OrderStatusEnum::DISPUTED,
        OrderStatusEnum::CANCEL_PENDING,
    ];

    private const OPEN_PROJECT_STATUSES = [
        ProjectStatusEnum::IN_PROGRESS,
        ProjectStatusEnum::DISPUTED,
        ProjectStatusEnum::CANCEL_PENDING,
    ];

    private const OPEN_PROPOSAL_STATUSES = [
        ProposalStatusEnum::IN_PROGRESS,
        ProposalStatusEnum::DISPUTED,
        ProposalStatusEnum::CANCEL_PENDING,
    ];

    /**
     * What stops this account from being deleted now (empty = can delete).
     *
     * @return array<int, array{code: string, message: string}>
     */
    public function blockers(User $user): array
    {
        $id = $user->getAttribute('id');
        $blockers = [];

        $orderIds = Order::query()
            ->where(fn ($q) => $q->where('seeker_id', $id)->orWhere('provider_id', $id))
            ->pluck('id', 'id');

        $openOrders = Order::query()
            ->whereIn('id', $orderIds)
            ->whereIn('status', $this->values(self::OPEN_ORDER_STATUSES))
            ->count();

        if ($openOrders > 0) {
            $blockers[] = $this->blocker('open_orders', __('You have orders in progress, finish or cancel them first'));
        }

        $openProjects = Project::query()->where('user_id', $id)
            ->whereIn('status', $this->values(self::OPEN_PROJECT_STATUSES))->exists()
            || Proposal::query()->where('user_id', $id)
                ->whereIn('status', $this->values(self::OPEN_PROPOSAL_STATUSES))->exists();

        if ($openProjects) {
            $blockers[] = $this->blocker('open_projects', __('You have projects in progress, finish or cancel them first'));
        }

        if ($user->walletBalance() > 0.009) {
            $blockers[] = $this->blocker('wallet_balance', __('Your wallet still has a balance, withdraw it first'));
        }

        if ($user->paymentRequests()->where('status', PaymentRequestStatusEnum::PENDING->value)->exists()) {
            $blockers[] = $this->blocker('pending_withdrawal', __('You have a withdrawal request under review'));
        }

        $projectIds = Project::query()->where('user_id', $id)->pluck('id');
        $pendingRefund = RefundRequest::query()
            ->where('status', RefundRequestStatusEnum::PENDING->value)
            ->where(function ($q) use ($orderIds, $projectIds) {
                $q->where(fn ($o) => $o->where('refundable_type', Order::class)->whereIn('refundable_id', $orderIds->values()))
                    ->orWhere(fn ($p) => $p->where('refundable_type', Project::class)->whereIn('refundable_id', $projectIds));
            })
            ->exists();

        if ($pendingRefund) {
            $blockers[] = $this->blocker('pending_refund', __('You have a refund request under review'));
        }

        return $blockers;
    }

    /**
     * Close the account now. Call only when blockers() is empty.
     */
    public function delete(User $user, ?string $reason = null): void
    {
        DB::transaction(function () use ($user, $reason) {
            $user->forceFill([
                'account_deleted_at' => now(),
                'deletion_reason' => $reason ? Str::limit($reason, 490) : null,
                'status' => UserStatusEnum::DEACTIVATED->value,
                'fcm_token' => null,
            ])->save();

            // Off the app at once: services, works and projects nobody worked on yet.
            $user->services()->update(['hidden' => true]);
            $user->portfolios()->update(['hidden' => true]);
            $user->projects()
                ->whereIn('status', [ProjectStatusEnum::DRAFT->value, ProjectStatusEnum::PENDING->value])
                ->update(['status' => ProjectStatusEnum::CANCELLED->value]);

            // Every open session ends (login is refused from now on too).
            $user->tokens()->update(['revoked' => true]);
        });
    }

    /**
     * Wipe the personal data of one deleted account (after the grace period).
     */
    public function purge(User $user): void
    {
        DB::transaction(function () use ($user) {
            foreach ($user->avatar()->get() as $avatar) {
                Storage::disk($avatar->disk)->delete($avatar->path);
                $avatar->delete();
            }

            $user->bankAccount()?->delete();

            $user->forceFill([
                'name' => 'مستخدم محذوف',
                // Frees the real email and mobile for a new account.
                'email' => 'deleted-' . $user->getAttribute('id') . '@deleted.moawen.sa',
                'mobile' => null,
                'password' => Hash::make(Str::random(64)),
                'fcm_token' => null,
                'email_verification_otp' => null,
                'personal_data_purged_at' => now(),
            ])->save();
        });
    }

    public function isDeleted(User $user): bool
    {
        return $user->getAttribute('account_deleted_at') !== null;
    }

    private function blocker(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }

    private function values(array $cases): array
    {
        return array_map(fn ($case) => $case->value, $cases);
    }
}
