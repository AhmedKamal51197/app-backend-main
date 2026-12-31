<?php

namespace App\Http\Resources\Api\Service;

use App\Http\Resources\Api\Chat\ChatResource;
use App\Http\Resources\Api\Attachment\AttachmentResource;
use App\Http\Resources\Api\Category\CategoryResource;
use App\Http\Resources\Api\Package\PackageResource;
use App\Http\Resources\Api\SubCategory\SubCategoryResource;
use App\Http\Resources\Api\User\UserMiniResource;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defines the service resource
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
            'category_id' => $this->category?->uuid,
            'sub_category_id' => $this->subCategory?->uuid,
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'sub_category' => SubCategoryResource::make($this->whenLoaded('subCategory')),
            // A keyword waiting for review is visible to the user who typed it only.
            'skills' => ServiceSkillResource::collection($this->whenLoaded('skills', fn () => $this->skills
                ->filter(fn ($tag) => !$tag->skill?->isPending()
                    || (int) $tag->skill->suggested_by === (int) auth()->id())
                ->values())),
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
            'packages' => $this->whenLoaded('packages', fn () => PackageResource::ofService($this->resource->packages)),
            'rate' => $this->averageRate(),
            'rates' => $this->ratingsCount(),
            'is_favorite' => $this->isFavorite(),
            // The viewer's own service: hide the favourite heart, show edit instead.
            'is_owner' => (bool) $request->user() && (int) $request->user()->id === (int) $this->user_id,
            'is_approved' => $this->is_approved,
            'hidden' => $this->hidden,
            // the owner only: who hid it (admin | provider), why, new or edited, and is it bought now (= can't be edited)
            $this->mergeWhen($request->user() && (int) $request->user()->id === (int) $this->user_id, fn () => $this->resource->visibilityInfo() + [
                'has_active_orders' => $this->resource->hasActiveOrders(),
            ]),
            // under_review | approved | rejected (rejected = an admin rejected it, see rejection_reason)
            'review_status' => $this->is_approved ? 'approved' : ($this->rejected_at ? 'rejected' : 'under_review'),
            'rejection_reason' => $this->is_approved ? null : $this->rejection_reason,
            'rejected_at_iso' => $this->is_approved ? null : $this->rejected_at?->toIso8601String(),
            'purchase_count' => $this->when(isset($this->purchase_count), $this->purchase_count),
            'total_revenue' => $this->when(isset($this->total_revenue), $this->total_revenue),
            'first_package_price' => $this->when(isset($this->first_package_price), $this->first_package_price),
            'user' => UserMiniResource::make($this->whenLoaded('user')),
            'seekers' => $this->when(isset($this->seekers), UserMiniResource::collection($this->seekers ?? [])),
            'ordered_at' => $this->when(isset($this->order_date), $this->order_date),
            'completed_at' => $this->when(isset($this->completed_at), $this->completed_at),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
            'updated_at_iso' => $this->updated_at?->toIso8601String(),
            'chats' =>  ChatResource::collection($this->whenLoaded('chats'))
        ];
    }
}
