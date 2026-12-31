<?php

namespace App\Http\Resources\Api\Order;

use App\Enums\OrderStatusEnum;
use App\Http\Resources\Api\Attachment\AttachmentResource;
use App\Http\Resources\Api\Category\CategoryResource;
use App\Http\Resources\Api\Package\PackageResource;
use App\Http\Resources\Api\Project\ProjectResource;
use App\Http\Resources\Api\Rate\RateResource;
use App\Http\Resources\Api\SubCategory\SubCategoryResource;
use App\Http\Resources\Api\User\UserMiniResource;
use App\Models\Project;
use App\Models\ServicePackage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defines the order resource
 */
class OrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     *
     * @return array
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->uuid,
            'time' => $this->time,
            'code' => $this->code,
            'price' => $this->price,
            // a service bought with extras: price and time are the totals
            'package_price' => $this->resource->packagePrice(),
            'extras' => $this->extras ?? [],
            'commissions' => $this->commissions,
            'status' => $this->status,
            // A single reason field for the frontend, populated when the order was cancelled or disputed.
            'reason' => $this->cancellation_reason ?? $this->disputed_reason,
            'approved_at' => $this->approved_at?->format('Y-m-d H:i:s'),
            'approved_at_iso' => $this->approved_at?->toIso8601String(),
            // work starts when the freelancer accepts the order
            'started_at' => $this->approved_at?->format('Y-m-d H:i:s'),
            'started_at_iso' => $this->approved_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->format('Y-m-d H:i:s'),
            'completed_at_iso' => $this->completed_at?->toIso8601String(),
            'released_at' => $this->released_at?->format('Y-m-d H:i:s'),
            'released_at_iso' => $this->released_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->format('Y-m-d H:i:s'),
            'cancelled_at_iso' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'cancelled_by' => $this->cancelled_by,
            // same shape as on projects (null = no request)
            'cancellation' => $this->resource->cancellationInfo($request->user()),
            // the last delivery: its message and files (null = nothing delivered yet)
            'delivery' => $this->whenLoaded('histories', fn () => $this->delivery()),
            // the last change the client asked for (null = none)
            'revision_request' => $this->whenLoaded('histories', fn () => $this->revisionRequest()),
            'disputed_reason' => $this->disputed_reason,
            'disputed_by' => $this->disputed_by,
            'provider' => UserMiniResource::make($this->whenLoaded('provider')),
            'seeker' => UserMiniResource::make($this->whenLoaded('seeker')),
            'orderable' => $this->whenLoaded('orderable', fn() => $this->resolveOrderable()),
            'messages' => OrderMessageResource::collection($this->whenLoaded('messages')),
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
            'histories' => OrderHistoryResource::collection($this->whenLoaded('histories')),
            'renewals' => OrderResource::collection($this->whenLoaded('renewals')),
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'sub_category' => SubCategoryResource::make($this->whenLoaded('subCategory')),
            'rates' => RateResource::collection($this->whenLoaded('rates')),
            'main_order' => $this->main_order,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
            'updated_at_iso' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function delivery(): ?array
    {
        $delivery = $this->histories
            ->where('status', OrderStatusEnum::RELEASE_PENDING->value)
            ->where('details', '!=', 'rated')
            ->sortByDesc('id')
            ->first();

        return $delivery ? [
            'message' => $delivery->details,
            'attachments' => AttachmentResource::collection($delivery->attachments),
            'delivered_at_iso' => $delivery->created_at?->toIso8601String(),
        ] : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function revisionRequest(): ?array
    {
        $revision = $this->histories
            ->where('status', OrderStatusEnum::REVISION->value)
            ->sortByDesc('id')
            ->first();

        return $revision ? [
            'details' => $revision->details,
            'requested_at_iso' => $revision->created_at?->toIso8601String(),
        ] : null;
    }

    /**
     * Resolve the orderable resource
     *
     * @return ProjectResource|PackageResource|null
     */
    protected function resolveOrderable()
    {
        return match (true) {
            $this->orderable instanceof Project => ProjectResource::make($this->orderable),
            $this->orderable instanceof ServicePackage => PackageResource::make($this->orderable),
            default => null,
        };
    }
}
