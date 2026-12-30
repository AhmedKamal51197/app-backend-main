<?php

namespace App\Http\Resources\Api\Portfolio;

use App\Http\Resources\Api\Attachment\AttachmentResource;
use App\Http\Resources\Api\Category\CategoryResource;
use App\Http\Resources\Api\PortfolioSkillResource\PortfolioSkillResource;
use App\Http\Resources\Api\SubCategory\SubCategoryResource;
use App\Http\Resources\Api\User\UserResource;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defined portfolio resource
 */
class PortfolioResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param $request
     *
     * @return array
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->uuid,
            'title' => $this->title,
            'description' => $this->description,
            'hidden' => $this->hidden,
            // under_review | approved | rejected
            'review_status' => $this->is_approved ? 'approved' : ($this->rejected_at ? 'rejected' : 'under_review'),
            // the owner and the dashboard: who hid it, why, and the review
            $this->mergeWhen($request->is('admin/*') || ($request->user() && (int) $request->user()->id === (int) $this->user_id), fn () => $this->resource->visibilityInfo() + [
                'rejection_reason' => $this->is_approved ? null : $this->rejection_reason,
                'rejected_at_iso' => $this->is_approved ? null : $this->rejected_at?->toIso8601String(),
            ]),
            'is_favorite' => $this->isFavorite(),
            'is_owner' => (bool) $request->user() && (int) $request->user()->id === (int) $this->user_id,
            'favorites_count' => $this->favorites_count ?? $this->favorites()->count(),
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'sub_category' => SubCategoryResource::make($this->whenLoaded('subCategory')),
            'skills' => PortfolioSkillResource::collection($this->whenLoaded('skills')),
            // Public card of the owner: other users' email stays private.
            'user' => $this->whenLoaded('user', fn () => $this->user
                ? collect(UserResource::make($this->user)->resolve($request))
                    ->when((int) $this->user->id !== (int) auth('api')->id(), fn ($data) => $data->except(['email', 'pending_email', 'mobile']))
                    ->all()
                : null),
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
            'updated_at_iso' => $this->updated_at?->toIso8601String(),
        ];
    }
}
