<?php

namespace App\Services\Proposal;

use Illuminate\Database\Eloquent\Builder;
use App\Enums\ProposalStatusEnum;
use App\Services\Notification\UserNotifier;
use App\Actions\Attachments\StoreAttachmentAction;
use App\Enums\ProjectStatusEnum;
use App\Events\LogExceptionEvent;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\User;
use Exception;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * A class defines the proposal service
 */
class ProposalService
{
    /**
     * Get all proposals
     *
     * @param User $user
     * @param int $perPage
     *
     * @return LengthAwarePaginator
     */
    public function index(User $user, int $perPage, ?string $hireStatus = null): LengthAwarePaginator
    {
        $query = Proposal::query()
            // the project lets the app open the project details (project.id)
            ->with(['attachments', 'project.category', 'project.subCategory', 'project.user'])
            ->where('user_id', $user->id);

        if ($hireStatus && in_array($hireStatus, self::HIRE_STATUSES, true)) {
            $this->whereHireStatus($query, $hireStatus);
        }

        return $query->orderByDesc('created_at')->paginate($perPage);
    }

    /**
     * Where the freelancer stands on each project he applied to ("My projects" tabs):
     * pending   = waiting for the client
     * active    = hired (paid), in progress, disputed or waiting for cancellation
     * completed = done
     * excluded  = the client hired another freelancer
     * cancelled = the project or the order was cancelled / refunded
     */
    public const HIRE_STATUSES = ['pending', 'active', 'completed', 'excluded', 'cancelled'];

    public function whereHireStatus(Builder $query, string $hireStatus): Builder
    {
        $openProject = fn ($q) => $q->where('status', ProjectStatusEnum::PENDING->value);

        return match ($hireStatus) {
            'pending' => $query->where('status', ProposalStatusEnum::PENDING->value)->whereHas('project', $openProject),
            'active' => $query->whereIn('status', [
                ProposalStatusEnum::ACCEPTED->value, ProposalStatusEnum::IN_PROGRESS->value,
                ProposalStatusEnum::DISPUTED->value, ProposalStatusEnum::CANCEL_PENDING->value,
            ]),
            'completed' => $query->where('status', ProposalStatusEnum::COMPLETED->value),
            'excluded' => $query->where('status', ProposalStatusEnum::REJECTED->value),
            'cancelled' => $query->where(fn ($q) => $q
                ->whereIn('status', [ProposalStatusEnum::CANCELLED->value, ProposalStatusEnum::REFUNDED->value])
                ->orWhere(fn ($q) => $q->where('status', ProposalStatusEnum::PENDING->value)->whereDoesntHave('project', $openProject))),
            default => $query,
        };
    }

    /**
     * Number of the freelancer's proposals in each "My projects" tab.
     */
    public function hireStatusCounts(User $user): array
    {
        $counts = ['all' => Proposal::query()->where('user_id', $user->id)->count()];
        foreach (self::HIRE_STATUSES as $status) {
            $counts[$status] = $this->whereHireStatus(Proposal::query()->where('user_id', $user->id), $status)->count();
        }

        return $counts;
    }

    /**
     * Store new proposal
     *
     * @param User $user
     * @param array $data
     *
     * @return Proposal
     *
     * @throws Exception
     */
    public function store(User $user, array $data): Proposal
    {
        $project = Project::where('uuid', $data['project_id'])->firstOrFail();

        $this->validateProposal($user, $project, $data);

        DB::beginTransaction();
        try {
            $proposal = Proposal::create([
                'description' => $data['description'],
                'price' => $data['price'],
                'time' => $data['time'],
                'project_id' => $project->id,
                'user_id' => $user->id,
            ]);

            if (isset($data['attachments'])) {
                StoreAttachmentAction::store($proposal, $data['attachments'], 'attachments');
            }

            UserNotifier::send($project->user, 'proposal_received',
                ['project' => $project->title, 'name' => $user->name, 'amount' => $proposal->price],
                ['project_id' => $project->uuid, 'proposal_id' => $proposal->uuid],
                'proposal_received:' . $proposal->uuid);

            DB::commit();

            return $proposal->fresh(['attachments', 'project.category', 'project.subCategory', 'project.user']);

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Validate proposal data
     *
     * @param User $user
     * @param Project $project
     * @param array $data
     *
     * @return void
     *
     * @throws Exception
     */
    private function validateProposal(User $user, Project $project, array $data): void
    {
        if (!$user->hasRole('provider')) {
            throw new Exception(__('Only service providers can submit proposals'));
        }

        if ((int) $project->user_id === (int) $user->id) {
            throw new Exception(__('You cannot submit a proposal on your own project'));
        }

        if (!$project->is_approved || $project->status !== ProjectStatusEnum::PENDING->value) {
            throw new Exception(__('This project is not open for proposals'));
        }

        $existingProposal = Proposal::where('user_id', $user->id)
            ->where('project_id', $project->id)
            ->exists();

        if ($existingProposal) {
            throw new Exception(__('You have already submitted a proposal for this project'));
        }

        $this->validateTerms($project, $data);
    }

    /**
     * Edit a proposal while the project is still open and it isn't accepted yet
     *
     * @param User $user
     * @param Proposal $proposal
     * @param array $data
     *
     * @return Proposal
     *
     * @throws Exception
     */
    public function edit(User $user, Proposal $proposal, array $data): Proposal
    {
        $project = $proposal->project;

        if ((int) $proposal->user_id !== (int) $user->id) {
            throw new Exception(__('This action is unauthorized.'));
        }

        if ($proposal->is_selected || $project->status !== ProjectStatusEnum::PENDING->value) {
            throw new Exception(__('This proposal can no longer be edited'));
        }

        $this->validateTerms($project, [
            'price' => $data['price'] ?? $proposal->price,
            'time' => $data['time'] ?? $proposal->time,
        ]);

        $proposal->update($data);

        return $proposal->fresh(['attachments', 'project.category', 'project.subCategory', 'project.user']);
    }

    /**
     * Check the proposal price and time fit the project limits
     *
     * @param Project $project
     * @param array $data
     *
     * @return void
     *
     * @throws Exception
     */
    private function validateTerms(Project $project, array $data): void
    {
        if ($data['price'] < $project->min_price) {
            throw new Exception(__('The proposal price is below the minimum required price for this project'));
        }

        if ($data['price'] > $project->max_price) {
            throw new Exception(__('The proposal price exceeds the maximum allowed price for this project'));
        }

        if ($data['time'] > $project->time) {
            throw new Exception(__('The proposal time exceeds the maximum allowed time for this project'));
        }
    }
}
