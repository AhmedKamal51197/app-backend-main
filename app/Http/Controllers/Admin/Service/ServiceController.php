<?php

namespace App\Http\Controllers\Admin\Service;

use App\Http\Controllers\Admin\BaseAdminController;
use App\Http\Requests\Admin\Service\ServiceIndexRequest;
use App\Http\Resources\Admin\Service\ServiceResource;
use App\Enums\OrderDirectionEnum;
use App\Enums\TimePeriodEnum;
use App\Models\Service;
use App\Models\Setting;
use App\Services\Notification\UserNotifier;
use App\Services\Service\AdminServiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A class defines the Service controller
 */
class ServiceController extends BaseAdminController
{
    /**
     * Call the service
     *
     * @param AdminServiceService $adminServiceService
     */
    public function __construct(protected AdminServiceService $adminServiceService)
    {
    }

    /**
     * List of the system Services
     *
     * @param ServiceIndexRequest $request
     *
     * @return JsonResponse
     */
    public function index(ServiceIndexRequest $request): JsonResponse
    {
        $validated = $request->validated();
        
        $data = [
            'search' => $validated['search'] ?? '',
            'limit' => $validated['limit'] ?? Setting::PAGE_RESULT_LIMIT,
            'page' => $validated['page'] ?? Setting::PAGE,
            'status' => $validated['status'] ?? null,
            'order_by' => $validated['order_by'] ?? OrderDirectionEnum::LATEST->value,
            'services_categories_rate' => $validated['services_categories_rate'] ?? TimePeriodEnum::MONTHLY->value,
        ];

        $result = $this->adminServiceService->index($data);

        return response()->json([
            'error' => false,
            'message' => '',
            'data' => ServiceResource::collection($result['services']),
            'analytics' => $result['analytics'],
            'meta' => $result['meta'],
        ]);
    }

    /**
     * Show Service
     *
     * @param Service $service
     *
     * @return JsonResponse
     */
    public function show(Service $service): JsonResponse
    {
        $service->load([
            'user',
            'category',
            'subCategory',
            'attachments',
            'packages.features',
            'rates',
            'skills.skill',
            'orders.seeker',
            // the conversations about this service, the newest first
            'chats' => fn ($query) => $query->orderByDesc('last_message_at')->orderByDesc('id'),
            'chats.participants',
            'chats.messages.attachments',
            // the author stays known after an admin deleted the account
            'chats.messages.sender' => fn ($query) => $query->withTrashed(),
        ]);
        // the page is already about this service: not repeated inside every chat
        $service->chats->each(fn ($chat) => $chat->setRelation('chattable', null));

        $analytics = $this->adminServiceService->getServiceAnalytics($service);

        $response = $this->jsonSuccess(ServiceResource::make($service));
        $responseData = json_decode($response->getContent(), true);

        $responseData['analytics'] = $analytics;

        return response()->json($responseData);
    }

    /**
     * Toggle service approval status
     *
     * @param Service $service
     *
     * @return JsonResponse
     */
    public function approve(Service $service): JsonResponse
    {
        // Kept as a toggle for the dashboard; only the change to "approved" notifies the freelancer.
        $approving = !$service->is_approved;

        $service->update($approving
            ? ['is_approved' => true, 'first_approved_at' => $service->first_approved_at ?? now(), 'rejected_at' => null, 'rejection_reason' => null]
            : ['is_approved' => false]);

        if ($approving && !$service->custom_offer) {
            UserNotifier::send($service->user, 'service_approved',
                ['service' => $service->title],
                ['service_id' => $service->uuid],
                'service_approved:' . $service->uuid);
        }

        return $this->jsonSuccess(ServiceResource::make($service));
    }

    /**
     * Reject a service (optional reason shown to the freelancer)
     *
     * @param Request $request
     * @param Service $service
     *
     * @return JsonResponse
     */
    public function reject(Request $request, Service $service): JsonResponse
    {
        $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $reason = trim((string) $request->input('reason', '')) ?: null;

        $service->update([
            'is_approved' => false,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
        ]);

        UserNotifier::send($service->user, 'service_rejected',
            ['service' => $service->title, 'reason' => $reason],
            ['service_id' => $service->uuid],
            'service_rejected:' . $service->uuid . ':' . $service->rejected_at->timestamp);

        return $this->jsonSuccess(ServiceResource::make($service), __('Service rejected successfully'));
    }

    /**
     * Toggle service hidden status
     *
     * @param Service $service
     *
     * @return JsonResponse
     */
    public function toggleHidden(Request $request, Service $service): JsonResponse
    {
        $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $service->toggleHiddenBy('admin', $request->input('reason'));

        if ($service->hidden && !$service->custom_offer) {
            UserNotifier::send($service->user, 'service_hidden',
                ['service' => $service->title, 'reason' => $service->hidden_reason],
                ['service_id' => $service->uuid],
                'service_hidden:' . $service->uuid . ':' . now()->timestamp);
        }

        return $this->jsonSuccess(ServiceResource::make($service));
    }

    /**
     * Delete service
     *
     * @param Service $service
     *
     * @return JsonResponse
     */
    public function delete(Service $service): JsonResponse
    {
        $service->delete();

        return response()->json([
            'error' => false,
            'message' => 'Service deleted successfully',
        ]);
    }
}
