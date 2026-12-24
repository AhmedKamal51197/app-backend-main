<?php

namespace App\Http\Controllers\Api\Proposal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Proposal\EditProposalRequest;
use App\Http\Requests\Api\Proposal\StoreProposalRequest;
use App\Http\Resources\Api\Proposal\ProposalResource;
use App\Models\Proposal;
use App\Models\Setting;
use App\Services\Proposal\ProposalService;
use App\Traits\ApiResponse;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A class defines the Proposal controller actions
 */
class ProposalController extends Controller
{
    use ApiResponse;

    /**
     * Load the service
     *
     * @param ProposalService $service
     */
    public function __construct(protected ProposalService $service)
    {
    }

    /**
     * Get user Proposals
     *
     * @param Request $request
     *
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        // ?status=pending|active|completed|excluded|cancelled (the "My projects" tabs)
        $proposals = $this->service->index(request()->user(), (int) $request->input('limit', Setting::PAGE_RESULT_LIMIT), $request->input('status'));

        return $this->jsonSuccess(ProposalResource::collection($proposals));
    }

    /**
     * GET proposals/counts: how many of my proposals are in each "My projects" tab.
     */
    public function counts(Request $request): JsonResponse
    {
        return $this->jsonSuccess($this->service->hireStatusCounts($request->user()));
    }

    /**
     * Store Proposal data
     *
     * @param StoreProposalRequest $request
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function store(StoreProposalRequest $request): JsonResponse
    {
        $proposal = $this->service->store(request()->user(), $request->validated());

        return $this->jsonSuccess(
            ProposalResource::make($proposal),
            __('Proposal created successfully')
        );
    }

    /**
     * Show Proposal
     *
     * @param Proposal $proposal
     *
     * @return JsonResponse
     */
    public function show(Proposal $proposal): JsonResponse
    {
        $this->authorize('own', $proposal);

        $proposal->load(['attachments', 'project.category', 'project.subCategory', 'project.user']);

        return $this->jsonSuccess(
            ProposalResource::make($proposal)
        );
    }

    /**
     * Edit Proposal
     *
     * @param EditProposalRequest $request
     * @param Proposal $proposal
     *
     * @return JsonResponse
     */
    public function edit(EditProposalRequest $request, Proposal $proposal): JsonResponse
    {
        $proposal = $this->service->edit(request()->user(), $proposal, $request->validated());

        return $this->jsonSuccess(
            ProposalResource::make($proposal),
            __('Proposal updated successfully')
        );
    }
}
