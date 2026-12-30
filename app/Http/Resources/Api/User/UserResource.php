<?php

namespace App\Http\Resources\Api\User;

use App\Http\Resources\Admin\Country\CountryResource;
use App\Http\Resources\Api\Attachment\AttachmentResource;
use App\Http\Resources\Api\BankAccount\BankAccountResource;
use App\Http\Resources\Api\Category\CategoryResource;
use App\Http\Resources\Api\SubCategory\SubCategoryResource;
use App\Http\Resources\Api\Education\EducationResource;
use App\Http\Resources\Api\PayPal\PayPalResource;
use App\Http\Resources\Api\Portfolio\PortfolioResource;
use App\Http\Resources\Api\UserCertificate\UserCertificateResource;
use App\Http\Resources\Api\UserSkillResource\UserSkillResource;
use App\Http\Resources\Api\UserSubCategory\UserSubCategoryResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defines user resource
 */
class UserResource extends JsonResource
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
            'username' => $this->username,
            'about' => $this->about,
            'specialization' => $this->resource->specializationTitle(),
            'specialization_own' => $this->specialization,
            'email' => $this->email,
            'mobile' => $this->mobile !== null ? (string) $this->mobile : null,
            // New email waiting for its code (the current `email` stays until confirmed).
            'pending_email' => $this->pending_email,
            'country_id' => $this->country?->uuid,
            'kyc_verified' => $this->isKycVerified(),
            'is_active' => true,
            // my own account only (null = not banned)
            'ban' => $this->when($request->user() && (int) $request->user()->id === (int) $this->id, fn () => $this->resource->banInfo()),
            'status' => $this->status,
            'has_bank_account' => $this->hasBankAccount(),
            'has_category' => $this->hasCategory(),
            // Always sent, so every screen (chat, home, settings, login) shows the same picture.
            'avatar' => $this->resource->loadMissing('avatar')->avatar
                ? AttachmentResource::make($this->resource->avatar)
                : null,
            'rating_avg' => $this->averageRate(),
            'rating_count' => $this->ratingsCount(),
            'completed_projects' => $this->completedProjects(),
            'portfolios' => PortfolioResource::collection($this->whenLoaded('portfolios')),
            'services' => [],
            'bank_details' => BankAccountResource::make($this->whenLoaded('bankAccount')),
            'paypal_details' => PayPalResource::make($this->whenLoaded('paypal')),
            // role = the side in use now; roles = all of them (client and freelancer can share an account)
            'role' => $this->resource->activeRole(),
            'roles' => $this->resource->getRoleNames(),
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'sub_category' => SubCategoryResource::make($this->whenLoaded('subCategory')),
            'country' => CountryResource::make($this->whenLoaded('country')),
            'sub_categories' => UserSubCategoryResource::collection($this->whenLoaded('userSubCategories')),
            'skills' => UserSkillResource::collection($this->whenLoaded('userSkills')),
            'educations' => EducationResource::collection($this->whenLoaded('educations')),
            'certificates' => UserCertificateResource::collection($this->whenLoaded('userCertificates')),
            'last_login_at' => $this->last_login_at?->format('Y-m-d H:i:s'),
            'last_login_at_iso' => $this->last_login_at?->toIso8601String(),
        ];
    }
}
