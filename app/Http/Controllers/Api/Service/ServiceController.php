<?php

namespace App\Http\Controllers\Api\Service;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\Api\Service\AddAttachmentRequest;
use App\Http\Requests\Api\Service\AddServicePackageRequest;
use App\Http\Requests\Api\Service\EditServicePackageRequest;
use App\Http\Requests\Api\Service\EditServiceRequest;
use App\Http\Requests\Api\Service\ManageSkillsRequest;
use App\Http\Requests\Api\Service\StoreServiceRequest;
use App\Http\Resources\Api\Service\ServiceResource;
use App\Models\Attachment;
use App\Models\Service;
use App\Models\ServicePackage;
use App\Models\Setting;
use App\Services\Service\ServiceService;
use Illuminate\Http\Request;
use Exception;
use Illuminate\Http\JsonResponse;

/**
 * A class defines the service controller
 */
class ServiceController extends BaseApiController
{
    /**
     * Load the service
     *
     * @param ServiceService $service
     */
    public function __construct(protected ServiceService $service)
    {
    }

    /**
     * Browse all available services
     *
     * @param Request $request
     *
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $services = $this->service->index(
            $request->input('search', ''),
            $request->input('limit', Setting::PAGE_RESULT_LIMIT),
            $request->input('page', Setting::PAGE),
            $request->input('category_id', ''),
            $request->input('user_id', ''),
            false
        );

        return $this->jsonSuccess(ServiceResource::collection($services));
    }

    /**
     * List of the services matching the current user's interests
     *
     * @param Request $request
     *
     * @return JsonResponse
     */
    public function indexInterests(Request $request): JsonResponse
    {
        $services = $this->service->indexByUserInterests(
            $request->user(),
            $request->input('limit', Setting::PAGE_RESULT_LIMIT),
            $request->input('page', Setting::PAGE)
        );

        return $this->jsonSuccess(ServiceResource::collection($services));
    }

    /**
     * List of the user services
     *
     * @param Request $request
     *
     * @return JsonResponse
     */
    public function indexUserServices(Request $request): JsonResponse
    {
        $services = $this->service->index(
            $request->input('search', ''),
            $request->input('limit', Setting::PAGE_RESULT_LIMIT),
            $request->input('page', Setting::PAGE),
            $request->input('category_id', ''),
            (string) $request->user()->id,
            true
        );

        return $this->jsonSuccess(ServiceResource::collection($services));
    }

    /**
     * Show the service
     *
     * @param Service $service
     *
     * @return JsonResponse
     */
    public function show(Service $service): JsonResponse
    {
        // Hidden, waiting for review or rejected: only its owner opens it, and the clients who bought it.
        if (!$service->isPurchasable() && !$this->canStillOpen($service)) {
            abort(404);
        }

        // The provider (with id) lets the app open the freelancer profile.
        $service->load(['attachments', 'category', 'skills', 'skills.skill', 'packages.features.feature', 'subCategory', 'user', 'user.avatar', 'user.category']);

        return $this->jsonSuccess(ServiceResource::make($service));
    }

    /**
     * Store service data
     *
     * @param StoreServiceRequest $request
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function store(StoreServiceRequest $request): JsonResponse
    {
        $service = $this->service->store(request()->user(), $request->validated());

        return $this->jsonSuccess(
            ServiceResource::make($service),
            __('Service created successfully')
        );
    }

    /**
     * Edit a single service package
     *
     * @param Service $service
     * @param ServicePackage $package
     * @param EditServicePackageRequest $request
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function editPackage(Service $service, ServicePackage $package, EditServicePackageRequest $request): JsonResponse
    {
        $this->authorize('own', $service);
        $this->assertNotActive($service);

        // Verify the package belongs to this service
        if ($package->service_id !== $service->id) {
            return $this->jsonError(__('Package does not belong to this service'), 403);
        }

        $service = $this->service->editServicePackage($service, $package, $request->validated());
        $service->sendToReview();

        return $this->jsonSuccess(
            ServiceResource::make($service),
            __('Service package updated successfully')
        );
    }

    /**
     * Add a package (extra) to the service
     */
    public function addPackage(Service $service, AddServicePackageRequest $request): JsonResponse
    {
        $this->authorize('own', $service);
        $this->assertNotActive($service);

        return $this->jsonSuccess(
            ServiceResource::make(tap($this->service->addServicePackage($service, $request->validated()), fn (Service $service) => $service->sendToReview())),
            __('Service package added successfully')
        );
    }

    /**
     * Delete a package (extra) of the service
     */
    public function deletePackage(Service $service, ServicePackage $package): JsonResponse
    {
        $this->authorize('own', $service);
        $this->assertNotActive($service);

        if ((int) $package->service_id !== (int) $service->id) {
            return $this->jsonError(__('Package does not belong to this service'), 403);
        }

        return $this->jsonSuccess(
            ServiceResource::make(tap($this->service->deleteServicePackage($service, $package), fn (Service $service) => $service->sendToReview())),
            __('Service package deleted successfully')
        );
    }

    /**
     * Edit service data
     *
     * @param Service $service
     * @param EditServiceRequest $request
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function edit(Service $service, EditServiceRequest $request): JsonResponse
    {
        $this->authorize('own', $service);
        $this->assertNotActive($service);

        $service = $this->service->edit($service, $request->validated());

        return $this->jsonSuccess(
            ServiceResource::make($service),
            __('Service updated successfully')
        );
    }

    /**
     * Delete the service
     *
     * @param Service $service
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function delete(Service $service): JsonResponse
    {
        $this->authorize('own', $service);
        $this->assertNotActive($service);

        $this->service->delete($service);

        return $this->jsonSuccess(__('Service deleted successfully'));
    }

    /**
     * Add attachment to service
     *
     * @param Service $service
     * @param AddAttachmentRequest $request
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function addAttachment(Service $service, AddAttachmentRequest $request): JsonResponse
    {
        $this->authorize('own', $service);
        $this->assertNotActive($service);

        $service = $this->service->addAttachment(request()->user(), $service, $request->validated());
        $service->sendToReview();

        return $this->jsonSuccess(
            ServiceResource::make($service),
            __('Attachment added successfully')
        );
    }

    /**
     * Delete service attachment
     *
     * @param Service $service
     * @param Attachment $attachment
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function deleteAttachment(Service $service, Attachment $attachment): JsonResponse
    {
        $this->authorize('own', $service);
        $this->assertNotActive($service);

        $service = $this->service->deleteAttachment($service, $attachment);
        $service->sendToReview();

        return $this->jsonSuccess(
            ServiceResource::make($service),
            __('Attachment deleted successfully')
        );
    }

    /**
     * Add skills to service
     *
     * @param Service $service
     * @param ManageSkillsRequest $request
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function addSkills(Service $service, ManageSkillsRequest $request): JsonResponse
    {
        $this->authorize('own', $service);
        $this->assertNotActive($service);

        $service = $this->service->storeServiceSkills(
            $service,
            $request->validated()['skill_ids'] ?? [],
            $request->validated()['new_skills'] ?? [],
            $request->user()
        );
        $service->sendToReview();

        return $this->jsonSuccess(
            ServiceResource::make($service),
            __('Skills added successfully')
        );
    }

    /**
     * Remove skills from service
     *
     * @param Service $service
     * @param ManageSkillsRequest $request
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function removeSkills(Service $service, ManageSkillsRequest $request): JsonResponse
    {
        $this->authorize('own', $service);
        $this->assertNotActive($service);

        $service = $this->service->removeServiceSkills($service, $request->validated()['skill_ids'] ?? []);
        $service->sendToReview();

        return $this->jsonSuccess(
            ServiceResource::make($service),
            __('Skills removed successfully')
        );
    }

    /**
     * Show the service to clients again, or hide it for a while (the owner)
     */
    public function toggleHidden(Service $service): JsonResponse
    {
        $this->authorize('own', $service);

        return $this->jsonSuccess(
            ServiceResource::make($service->toggleHiddenBy('provider')),
            $service->hidden ? __('Your service is hidden now') : __('Your service is visible now')
        );
    }

    /** Bought and not finished: the client must get what they paid for. */
    private function assertNotActive(Service $service): void
    {
        if ($service->hasActiveOrders()) {
            throw new Exception(__('This service has an active order, you can change it when the order ends'));
        }
    }

    private function canStillOpen(Service $service): bool
    {
        $viewerId = (int) auth('api')->id();

        return $viewerId && ((int) $service->user_id === $viewerId || \App\Models\Order::query()
            ->where('seeker_id', $viewerId)
            ->where('orderable_type', ServicePackage::class)
            ->whereIn('orderable_id', ServicePackage::withTrashed()->where('service_id', $service->id)->select('id'))
            ->exists());
    }
}
