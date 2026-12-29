<?php

namespace App\Http\Resources\Api\User;

use App\Http\Resources\Api\Attachment\AttachmentResource;
use App\Http\Resources\Api\UserCategory\UserCategoryResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defines a mini user resource
 */
class UserMiniResource extends JsonResource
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
            'name' => $this->name,
            'status' => $this->status,
            // Other users' emails stay private; only the user sees their own
            'email' => $this->when((int) $this->id === (int) auth()->id(), $this->email),
            // Always sent, so every screen (chat, home, settings, login) shows the same picture.
            'avatar' => $this->resource->loadMissing('avatar')->avatar
                ? AttachmentResource::make($this->resource->avatar)
                : null,
            // role = the side in use now; roles = all of them
            'role' => $this->resource->activeRole(),
            'roles' => $this->resource->getRoleNames(),
            // "Verified" badge (identity approved), for freelancers and clients alike.
            'kyc_verified' => $this->resource->isKycVerified(),
            // Job title written by the user (falls back to the main category); show it under the name instead of the role.
            'specialization' => $this->resource->specializationTitle(),
            // Bio for cards (the app shows the first 2 lines).
            'about' => $this->about,
            'services_count' => (int) ($this->published_services_count ?? $this->publishedServices()->count()),
            // Only on lists that ask for it (freelancer cards, favourites).
            'is_favorite' => $this->when($this->resource->getAttribute('is_favorited') !== null, fn () => (bool) $this->resource->getAttribute('is_favorited')),
            'rate' => $this->averageRate(),
            'rates_number' => $this->ratingsCount(),
            'category' => UserCategoryResource::make($this->whenLoaded('category')),
            'last_login_at' => $this->last_login_at?->format('Y-m-d H:i:s'),
            'last_login_at_iso' => $this->last_login_at?->toIso8601String(),
        ];
    }
}
