<?php

namespace App\Services\Project;

use App\Services\Notification\UserNotifier;
use App\Actions\Attachments\StoreAttachmentAction;
use App\Enums\ProjectStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Events\LogExceptionEvent;
use App\Models\Category;
use App\Models\Order;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\SubCategory;
use Exception;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use App\Models\User;

/**
 * A class defines the project service
 */
class ProjectService
{
    /**
     * Get projects with unified logic
     *
     * @param string $search
     * @param int $limit
     * @param int $page
     * @param string $status
     * @param string $userId
     * @param bool $isUserProjects
     *
     * @return LengthAwarePaginator
     */
    public function index(string $search, int $limit, int $page, string $status, string $userId, bool $isUserProjects = false): LengthAwarePaginator
    {
        $query = Project::query()->with(['user', 'category', 'subCategory', 'attachments', 'selectedProposal.user', 'rates']);

        if ($isUserProjects) {
            $query->where('user_id', $userId);
        } else {
            $query->whereNotIn('status', [ProjectStatusEnum::CANCELLED->value, ProjectStatusEnum::DRAFT->value])
                  ->where('is_approved', true);
        }

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if (!empty($status)) {
            $query->where('status', $status);
        }


        if (!empty($userId) && !$isUserProjects) {
            $query->where('user_id', $userId);
        }

        return $query->orderByDesc('created_at')
            ->paginate($limit, ['*'], 'page', $page);
    }

    /**
     * Store new project
     *
     * @param User $user
     * @param array $data
     *
     * @return Project
     *
     * @throws Exception
     */
    public function store(User $user, array $data): Project
    {
        DB::beginTransaction();
        try {
            $project = Project::create([
                'title' => $data['title'],
                'description' => $data['description'],
                'min_price' => $data['min_price'],
                'max_price' => $data['max_price'],
                'time' => $data['time'],
                'user_id' => $user->id,
                'category_id' => Category::where('uuid', $data['category_id'])->value('id'),
                'sub_category_id' => isset($data['sub_category_id']) ? SubCategory::where('uuid', $data['sub_category_id'])->value('id') : null,
                // Submitted straight for admin review: is_approved gates visibility,
                // so the project no longer waits as a draft for a publish call.
                'status' => ProjectStatusEnum::PENDING->value,
                'is_approved' => false,
            ]);

            if (isset($data['attachments'])) {
                StoreAttachmentAction::store($project, $data['attachments'], 'attachments');
            }

            DB::commit();

            return $project->fresh(['attachments', 'user', 'category', 'subCategory']);

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Publish project
     *
     * @param Project $project
     *
     * @return Project
     *
     * @throws Exception
     */
    public function publish(Project $project): Project
    {
        if ($project->status !== ProjectStatusEnum::DRAFT->value) {
            throw new Exception(__('Can only publish draft project'));
        }

        try {
            $project->update([
                'status' => ProjectStatusEnum::PENDING
            ]);

            return $project->fresh(['user.avatar', 'attachments', 'proposals.user', 'proposals.attachments', 'selectedProposal.user', 'selectedProposal.attachments', 'category', 'subCategory']);

        } catch (Exception $exception) {
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Cancel project
     *
     * @param Project $project
     * @param array $data
     *
     * @return Project
     *
     * @throws Exception
     */
    public function cancel(Project $project, array $data, bool $checkStatus = true): Project
    {
        // Paid: the request goes through the order, so the refund is requested too.
        if ($checkStatus && ($order = $project->orders()->whereIn('status', [
            \App\Enums\OrderStatusEnum::APPROVAL_PENDING->value,
            \App\Enums\OrderStatusEnum::IN_PROGRESS->value,
            \App\Enums\OrderStatusEnum::RELEASE_PENDING->value,
            \App\Enums\OrderStatusEnum::REVISION->value,
        ])->latest('id')->first())) {
            app(\App\Services\Order\OrderService::class)->requestCancel($order, $data);

            return $project->fresh(['user.avatar', 'attachments', 'proposals.user', 'proposals.attachments', 'selectedProposal.user', 'selectedProposal.attachments', 'category', 'subCategory']);
        }

        if ($checkStatus && $project->status !== ProjectStatusEnum::PENDING->value) {
            throw new Exception(__('Can only cancel pending projects'));
        }

        DB::beginTransaction();
        try {
            $project->update([
                'status' => ProjectStatusEnum::CANCEL_PENDING->value,
                'cancellation_reason' => $data['cancellation_reason'],
                'cancelled_at' => now()
            ]);

            if ($project->selectedProposal) {
                $project->selectedProposal->update([
                    'status' => ProposalStatusEnum::CANCEL_PENDING
                ]);
            }

            DB::commit();

            return $project->fresh(['user.avatar', 'attachments', 'proposals.user', 'proposals.attachments', 'selectedProposal.user', 'selectedProposal.attachments', 'category', 'subCategory']);

        }catch (Exception $exception){
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * The client takes back the cancel request (admin hasn't decided yet): the project goes
     * back to how it was. A paid project's request lives on its order, so it goes through the order.
     *
     * @throws Exception
     */
    public function withdrawCancel(Project $project, User $user): Project
    {
        if ($project->status !== ProjectStatusEnum::CANCEL_PENDING->value) {
            throw new Exception(__('There is no cancellation request to withdraw'));
        }

        $order = $project->orders()->where('status', \App\Enums\OrderStatusEnum::CANCEL_PENDING->value)->latest('id')->first();
        if ($order) {
            app(\App\Services\Order\OrderService::class)->withdrawCancel($order, $user);
        } else {
            if ((int) $project->user_id !== (int) $user->id) {
                throw new Exception(__('Only the person who requested the cancellation can withdraw it'));
            }
            // chosen but not paid = still open
            $paid = $this->isPaid($project);
            $project->update([
                'status' => $paid ? ProjectStatusEnum::IN_PROGRESS->value : ProjectStatusEnum::PENDING->value,
                'cancellation_reason' => null,
                'cancelled_at' => null,
            ]);
            $project->selectedProposal?->update(['status' => $paid ? ProposalStatusEnum::IN_PROGRESS->value : ProposalStatusEnum::PENDING->value]);
        }

        return $project->fresh(['user.avatar', 'attachments', 'proposals.user', 'proposals.attachments', 'selectedProposal.user', 'selectedProposal.attachments', 'category', 'subCategory']);
    }

    /**
     * Complete project
     *
     * @param Project $project
     *
     * @return Project
     *
     * @throws Exception
     */
    public function complete(Project $project): Project
    {
        if ($project->status !==  ProjectStatusEnum::IN_PROGRESS->value) {
            throw new Exception(__('Can only complete in-progress projects'));
        }

        DB::beginTransaction();
        try {
            $project->update([
                'status' => ProjectStatusEnum::COMPLETED->value,
                'completed_at' => now()
            ]);

            $project->selectedProposal->update([
                'status' => ProposalStatusEnum::COMPLETED
            ]);

            DB::commit();

            return $project->fresh(['user.avatar', 'attachments', 'proposals.user', 'proposals.attachments', 'selectedProposal.user', 'selectedProposal.attachments', 'category', 'subCategory']);

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Accept proposal for project
     *
     * @param Project $project
     * @param Proposal $proposal
     *
     * @return Project
     *
     * @throws Exception
     */
    public function acceptProposal(Project $project, Proposal $proposal): Project
    {
        // The client's choice before paying. Nothing is final and nobody is notified
        // until the payment is captured (see hireAfterPayment); until then the client
        // can still pick another proposal.
        $this->assertCanChooseProposal($project, $proposal);
        if ($proposal->user?->isBanned()) {
            throw new Exception(__('This freelancer is not available now'));
        }

        DB::beginTransaction();
        try {
            $project->proposals()->where('id', '!=', $proposal->id)->update(['is_selected' => false]);
            $project->update(['selected_proposal_id' => $proposal->id]);

            DB::commit();

            return $project->fresh(['user.avatar', 'attachments', 'proposals.user', 'proposals.attachments', 'selectedProposal.user', 'selectedProposal.attachments', 'category', 'subCategory']);

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Can the client (still) choose this proposal? Only while the project is open
     * and has not been paid for.
     *
     * @throws Exception
     */
    public function assertCanChooseProposal(Project $project, Proposal $proposal): void
    {
        if ($project->status !== ProjectStatusEnum::PENDING->value) {
            throw new Exception(__('Can only accept proposals for pending projects'));
        }

        if ($proposal->project_id !== $project->id) {
            throw new Exception(__('Proposal does not belong to this project'));
        }

        if ($this->isPaid($project)) {
            throw new Exception(__('Already there is an accepted proposal'));
        }
    }

    /**
     * The project already has an order, i.e. the client paid for a proposal.
     */
    public function isPaid(Project $project): bool
    {
        return Order::query()
            ->where('orderable_type', Project::class)
            ->where('orderable_id', $project->id)
            ->exists();
    }

    /**
     * The client paid for this proposal: the freelancer is hired.
     * The chosen proposal becomes accepted, the others rejected, and everybody is told.
     * Runs inside the payment transaction; notifications go out after commit.
     */
    public function hireAfterPayment(Project $project, Proposal $proposal): void
    {
        $project->update(['selected_proposal_id' => $proposal->id]);
        $project->setRelation('selectedProposal', $proposal);

        $proposal->update([
            'is_selected' => true,
            'status' => ProposalStatusEnum::ACCEPTED->value,
        ]);

        UserNotifier::send($proposal->user, 'proposal_accepted',
            ['project' => $project->title],
            ['project_id' => $project->uuid, 'proposal_id' => $proposal->uuid],
            'proposal_accepted:' . $proposal->uuid);

        // every other freelancer who applied learns the project went to someone else
        $project->proposals()
            ->where('id', '!=', $proposal->id)
            ->with('user')
            ->get()
            ->each(function (Proposal $other) use ($project) {
                $other->update([
                    'is_selected' => false,
                    'status' => $other->status === ProposalStatusEnum::PENDING->value ? ProposalStatusEnum::REJECTED->value : $other->status,
                ]);

                UserNotifier::send($other->user, 'proposal_rejected',
                    ['project' => $project->title],
                    ['project_id' => $project->uuid, 'proposal_id' => $other->uuid],
                    'proposal_rejected:' . $other->uuid);
            });
    }

    /**
     * Update project status when order is approved
     *
     * @param Project $project
     *
     * @return void
     *
     * @throws Exception
     */
    public function updateStatusWhenApproved(Project $project): void
    {
        DB::beginTransaction();
        try {
            $project->update([
                'status' => ProjectStatusEnum::IN_PROGRESS->value,
                'started_at' => now()
            ]);

            if ($project->selectedProposal) {
                $project->selectedProposal->update([
                    'status' => ProposalStatusEnum::IN_PROGRESS->value
                ]);
            }

            DB::commit();

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Update project status when order is rejected
     *
     * @param Project $project
     *
     * @return void
     *
     * @throws Exception
     */
    public function updateStatusWhenRejected(Project $project): void
    {
        DB::beginTransaction();
        try {
            $project->update([
                'status' => ProjectStatusEnum::CANCEL_PENDING->value,
                'cancellation_reason' => __('Order was rejected'),
                'cancelled_at' => now()
            ]);

            if ($project->selectedProposal) {
                $project->selectedProposal->update([
                    'status' => ProposalStatusEnum::CANCELLED
                ]);
            }

            DB::commit();

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }
}
