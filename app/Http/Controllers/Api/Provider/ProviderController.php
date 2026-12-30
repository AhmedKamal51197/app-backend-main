<?php

namespace App\Http\Controllers\Api\Provider;

use App\Enums\ProjectStatusEnum;
use App\Http\Controllers\Api\BaseApiController;
use App\Http\Resources\Api\Provider\ProviderResource;
use App\Models\User;
use App\Services\Provider\ProviderService;
use Illuminate\Http\JsonResponse;

/**
 * A class defines the provider controller
 */
class ProviderController extends BaseApiController
{
    /**
     * Load the service
     *
     * @param ProviderService $service
     */
    public function __construct(protected ProviderService $service)
    {
    }

    /**
     * Get User Information
     *
     * @param User $user
     *
     * @return JsonResponse
     */
    public function profile(User $user): JsonResponse
    {
        // Deleted accounts have no public profile.
        abort_if($user->account_deleted_at !== null, 404);

        $user->load([
            'category',
            'subCategory',
            'country',
            'userSubCategories', 'userSubCategories.subCategory', 'userSubCategories.subCategory.category',
            'userSkills', 'userSkills.skill',
            'avatar',
            'rates',
            'rates.user',
            'rates.order',
            'rates.order.orderable',
            'rates.order.orderable.service',
            'educations', 'educations.educationDegree', 'educations.image',
            // Hidden works stay off the public profile (the owner still sees them).
            'portfolios' => function ($query) use ($user) {
                if ((int) auth('api')->id() !== (int) $user->id) {
                    $query->visible();
                }
            },
            'portfolios.attachments', 'portfolios.duration', 'portfolios.industry',
            'portfolios.category', 'portfolios.subCategory',
            // A client's public projects (client profile / "preview my profile").
            'projects' => function ($query) {
                $query->where('is_approved', true)
                    ->whereNotIn('status', [ProjectStatusEnum::DRAFT->value, ProjectStatusEnum::CANCELLED->value])
                    ->latest();
            },
            'projects.category', 'projects.subCategory',
            // Only approved, enabled, visible services (not private custom offers)
            // belong on a provider's public profile — keep under-review ones off.
            'services' => function ($query) {
                $query->where('is_approved', true)
                    ->where('is_enabled', true)
                    ->where('hidden', false)
                    ->ownerNotBanned()
                    ->where('custom_offer', false);
            },
            'services.attachments', 'services.packages',
            'experiences', 'experiences.image',
            'userCertificates.file', 'userCertificates.certificate', 'userCertificates.certificate.provider', 'userCertificates',
        ]);

        return $this->jsonSuccess(ProviderResource::make($user));
    }
}
