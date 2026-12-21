<?php

namespace App\Http\Controllers\Admin\Project;

use App\Http\Controllers\Admin\BaseAdminController;
use App\Http\Resources\Admin\Project\ProjectResource;
use App\Models\Project;
use App\Models\Setting;
use App\Services\Notification\UserNotifier;
use App\Services\Project\AdminProjectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A class defines the Project controller
 */
class ProjectController extends BaseAdminController
{
    /**
     * Call the service
     *
     * @param AdminProjectService $service
     */
    public function __construct(protected AdminProjectService $service)
    {
    }

    /**
     * List of the system projects
     *
     * @param Request $request
     *
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $result = $this->service->index(
            $request->input('search', ''),
            $request->input('limit', Setting::PAGE_RESULT_LIMIT),
            $request->input('page', Setting::PAGE),
            $request->input('status', ''),
            $request->input('order_by', 'latest'),
            $request->input('projects_categories_rate', 'monthly'),
            $request->input('is_approved'),
        );

        $response = $this->jsonSuccess(ProjectResource::collection($result['projects'] ?? []));
        $responseData = json_decode($response->getContent(), true);

        $responseData['analytics'] = $result['analytics'] ?? [];
        $responseData['meta'] = $result['meta'] ?? [];

        return response()->json($responseData);
    }

    /**
     * Show project
     *
     * @param Project $project
     *
     * @return JsonResponse
     */
    public function show(Project $project): JsonResponse
    {
        $project = $this->service->show($project);

        return $this->jsonSuccess( ProjectResource::make($project));
    }

    /**
     * Approve cancellation request
     *
     * @param Project $project
     *
     * @return JsonResponse
     */
    public function approveCancellation(Project $project): JsonResponse
    {
        $project = $this->service->approveCancellation($project);

        return $this->jsonSuccess(ProjectResource::make($project), __('Cancellation approved successfully'));
    }

    /**
     * Toggle project approval status
     *
     * @param Project $project
     *
     * @return JsonResponse
     */
    public function approve(Project $project): JsonResponse
    {
        // Kept as a toggle for the dashboard; only the change to "approved" notifies the client.
        $approving = !$project->is_approved;

        $project->update($approving
            ? ['is_approved' => true, 'rejected_at' => null, 'rejection_reason' => null]
            : ['is_approved' => false]);

        if ($approving) {
            UserNotifier::send($project->user, 'project_approved',
                ['project' => $project->title],
                ['project_id' => $project->uuid],
                'project_approved:' . $project->uuid);
        }

        return $this->jsonSuccess(ProjectResource::make($project));
    }

    /**
     * Reject (unapprove) a project
     *
     * @param Project $project
     *
     * @return JsonResponse
     */
    public function reject(Request $request, Project $project): JsonResponse
    {
        $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $reason = trim((string) $request->input('reason', '')) ?: null;

        $project->update([
            'is_approved' => false,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
        ]);

        UserNotifier::send($project->user, 'project_rejected',
            ['project' => $project->title, 'reason' => $reason],
            ['project_id' => $project->uuid],
            'project_rejected:' . $project->uuid . ':' . $project->rejected_at->timestamp);

        return $this->jsonSuccess(ProjectResource::make($project), __('Project rejected successfully'));
    }

    /**
     * Reject cancellation request
     *
     * @param Project $project
     *
     * @return JsonResponse
     */
    public function rejectCancellation(Project $project): JsonResponse
    {
        $project = $this->service->rejectCancellation($project);

        return $this->jsonSuccess(ProjectResource::make($project), __('Cancellation rejected successfully'));
    }
}
