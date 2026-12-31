<?php

namespace App\Http\Resources\Admin\Service;

use App\Http\Resources\Admin\Chat\ChatResource;
use App\Http\Resources\Admin\Order\OrderResource;
use App\Http\Resources\Api\Attachment\AttachmentResource;
use App\Http\Resources\Api\Category\CategoryResource;
use App\Http\Resources\Api\Package\PackageResource;
use App\Http\Resources\Api\Rate\RateResource;
use App\Http\Resources\Api\Service\ServiceSkillResource;
use App\Http\Resources\Api\SubCategory\SubCategoryResource;
use App\Http\Resources\Api\User\UserMiniResource;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defines the admin service resource
 */
class ServiceResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->uuid,
            'title' => $this->title,
            'description' => $this->description,
            'client_guidelines' => $this->client_guidelines,
            'type' => $this->type,
            'is_enabled' => $this->is_enabled,
            'hidden' => $this->hidden,
            // hidden_by: admin | provider; review_type: new | update (null = nothing to review)
            $this->merge(fn () => $this->resource->visibilityInfo()),
            'has_active_orders' => $this->resource->hasActiveOrders(),
            'is_approved' => $this->is_approved,
            // under_review | approved | rejected (rejected = an admin rejected it, see rejection_reason)
            'review_status' => $this->is_approved ? 'approved' : ($this->rejected_at ? 'rejected' : 'under_review'),
            'rejection_reason' => $this->is_approved ? null : $this->rejection_reason,
            'rejected_at_iso' => $this->is_approved ? null : $this->rejected_at?->toIso8601String(),
            'custom_offer' => $this->custom_offer,
            'category_id' => $this->category?->uuid,
            'sub_category_id' => $this->subCategory?->uuid,
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'sub_category' => SubCategoryResource::make($this->whenLoaded('subCategory')),
            'skills' => ServiceSkillResource::collection($this->whenLoaded('skills')),
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
            'packages' => $this->whenLoaded('packages', fn () => PackageResource::ofService($this->resource->packages)),
            'purchase_count' => $this->when(isset($this->purchase_count), $this->purchase_count),
            'total_revenue' => $this->when(isset($this->total_revenue), $this->total_revenue),
            'first_package_price' => $this->when(isset($this->first_package_price), $this->first_package_price),
            'rate_avg' => $this->averageRate(),
            'rates_count' => $this->ratingsCount(),
            'status' => $this->when(isset($this->status), $this->status),
            'price' => $this->when(isset($this->price), $this->price),
            'is_favorite' => $this->isFavorite(),
            'user' => UserMiniResource::make($this->whenLoaded('user')),
            'seekers' => $this->when(isset($this->seekers), UserMiniResource::collection($this->seekers ?? [])),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
            'updated_at_iso' => $this->updated_at?->toIso8601String(),
            'rates' => RateResource::collection($this->whenLoaded('rate')),
            'ordered_at' => $this->when(isset($this->order_date), $this->order_date),
            'completed_at' => $this->when(isset($this->completed_at), $this->completed_at),
            'orders' => OrderResource::collection($this->whenLoaded('orders')),
            'chats' => ChatResource::collection($this->whenLoaded('chats')),
        ];
    }
}
