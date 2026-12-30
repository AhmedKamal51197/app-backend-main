<?php

namespace App\Http\Controllers\Api\Checkout;

use App\Enums\ProjectStatusEnum;
use App\Events\LogExceptionEvent;
use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\Api\Checkout\ProjectCheckoutRequest;
use App\Models\Project;
use App\Models\Proposal;
use App\Services\Project\ProjectService;
use App\Services\Checkout\CheckoutPricingService;
use App\Services\Checkout\ProjectCheckoutService;
use Exception;
use Illuminate\Http\JsonResponse;

/**
 * A class defines the Proposal checkout controller
 */
class ProjectCheckoutController extends BaseApiController
{
    /**
     * Call the service
     *
     * @param ProjectCheckoutService $service
     */
    public function __construct(protected ProjectCheckoutService $service)
    {
    }

    /**
     * Create checkout for accepted proposal
     *
     * @param ProjectCheckoutRequest $request
     *
     * @return JsonResponse
     */
    public function checkout(ProjectCheckoutRequest $request): JsonResponse
    {
        try {
            $data = $request->validated();

            $project = Project::where('uuid', $data['project_id'])->firstOrFail();
            $proposal = $this->proposal($project, $data['proposal_id'] ?? null);

            if ($error = $this->checkoutError($project, $proposal)) {
                return $this->jsonError($error);
            }

            $checkout = $this->service->checkout($project, request()->user(), $data, $proposal);

            return $this->jsonSuccess($checkout, __('Checkout created successfully'));

        } catch (Exception $exception) {
            event(new LogExceptionEvent($exception));

            return $this->jsonError(__('Error while creating checkout, please try again later'));
        }
    }

    /**
     * Invoice breakdown for the accepted proposal, shown before payment.
     *
     * @param ProjectCheckoutRequest $request
     *
     * @return JsonResponse
     */
    public function preview(ProjectCheckoutRequest $request): JsonResponse
    {
        $project = Project::where('uuid', $request->validated()['project_id'])->firstOrFail();
        $proposal = $this->proposal($project, $request->validated()['proposal_id'] ?? null);

        if ($error = $this->checkoutError($project, $proposal)) {
            return $this->jsonError($error);
        }

        return $this->jsonSuccess((new CheckoutPricingService())->breakdown((float) $proposal->price));
    }

    /**
     * Reason the current user can't pay for this project, or null when allowed.
     *
     * @param Project $project
     *
     * @return string|null
     */
    /**
     * The proposal to pay for: the one sent in proposal_id, else the one chosen before (older app builds).
     */
    private function proposal(Project $project, ?string $proposalUuid): ?Proposal
    {
        if ($proposalUuid) {
            return Proposal::where('uuid', $proposalUuid)->first();
        }

        return $project->selectedProposal;
    }

    private function checkoutError(Project $project, ?Proposal $proposal): ?string
    {
        if ((int) $project->user_id !== (int) request()->user()->id) {
            return __('This action is unauthorized.');
        }

        if (!$proposal) {
            return __('Please accept a proposal before payment');
        }

        if ((int) $proposal->project_id !== (int) $project->id) {
            return __('Proposal does not belong to this project');
        }

        if ($project->status !== ProjectStatusEnum::PENDING->value || app(ProjectService::class)->isPaid($project)) {
            return __('This project has already been paid or closed');
        }

        if ($proposal->user?->isBanned()) {
            return __('This freelancer is not available now');
        }

        return null;
    }
}
