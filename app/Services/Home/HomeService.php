<?php

namespace App\Services\Home;

use App\Enums\KycStatusEnum;
use App\Enums\ServiceTypeEnum;
use App\Enums\UserStatusEnum;
use App\Models\Category;
use App\Models\Portfolio;
use App\Models\Role;
use App\Models\Service;
use App\Models\Setting;
use App\Models\SubCategory;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * A class defines the home service
 */
class HomeService
{
    /**
     * Get all services
     *
     * @param int $perPage
     *
     * @return LengthAwarePaginator
     */
    public function oneTimeServices(int $perPage = Setting::PAGE_RESULT_LIMIT): LengthAwarePaginator
    {
        return Service::query()
            ->select('services.*')
            ->withRating()
            ->with(['attachments', 'category', 'subCategory', 'skills', 'skills.skill', 'packages', 'user' => fn ($q) => $q->withCount('publishedServices'), 'user.avatar', 'user.roles'])
            ->whereHas('user', function ($query) {
                $query->where('status', UserStatusEnum::ACTIVE->value)
                    ->whereHas('kycs', function ($query) {
                        $query->where('status', KycStatusEnum::APPROVED->value);
                    });
            })
            ->where('hidden', '=', false)
            ->ownerNotBanned()
            ->where('is_enabled', '=', true)
            // private custom offers are not public services
            ->where('custom_offer', '=', false)
            ->where('is_approved', '=', true)
            ->where('type', '=', ServiceTypeEnum::ONE_TIME->value)
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    /**
     * Get all part-time services
     *
     * @param int $perPage
     *
     * @return LengthAwarePaginator
     */
    public function partTimeServices(int $perPage = Setting::PAGE_RESULT_LIMIT): LengthAwarePaginator
    {
        return Service::query()
            ->select('services.*')
            ->withRating()
            ->with(['attachments', 'category', 'subCategory', 'skills', 'skills.skill', 'packages', 'user' => fn ($q) => $q->withCount('publishedServices'), 'user.avatar', 'user.roles'])
            ->where('type', '=', ServiceTypeEnum::PART_TIME->value)
            ->whereHas('user', function ($query) {
                $query->where('status', UserStatusEnum::ACTIVE->value)
                    ->whereHas('kycs', function ($query) {
                        $query->where('status', KycStatusEnum::APPROVED->value);
                    });
            })
            ->where('hidden', '=', false)
            ->ownerNotBanned()
            ->where('is_approved', '=', true)
            ->where('custom_offer', '=', false)
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    /**
     * Index users
     *
     * @param int $perPage
     *
     * @return LengthAwarePaginator
     */
    public function users(int $perPage = Setting::PAGE_RESULT_LIMIT): LengthAwarePaginator
    {
        $providerRoleId = Role::where('name', 'provider')->value('id');

        return User::query()
            ->whereHas('roles', function ($query) use ($providerRoleId) {
                $query->where('id', $providerRoleId);
            })
            ->where('status', '=', UserStatusEnum::ACTIVE->value)
            ->whereNull('account_deleted_at')
            ->with(['category', 'avatar', 'roles'])
            ->withCount('publishedServices')
            ->when(auth('api')->id(), fn ($query, $viewerId) => $query->withExists(['favoritedBy as is_favorited' => fn ($q) => $q->where('favorite_users.user_id', $viewerId)]))
            ->when(config('moawen.home_requires_kyc'), fn ($query) => $query->whereHas('kycs', function ($query) {
                $query->where('status', KycStatusEnum::APPROVED->value);
            }))
            // verified freelancers first
            ->withExists(['kycs as kyc_approved' => fn ($query) => $query->where('status', KycStatusEnum::APPROVED->value)])
            ->orderByDesc('kyc_approved')
            ->orderByDesc('published_services_count')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * Freelancers' works, visible to everyone.
     *
     * Only visible works with at least one file, from freelancers whose
     * identity is approved and whose account is not deleted.
     * "popular" (default): most favorited first, then newest.
     */
    public function portfolios(array $filters, int $perPage = Setting::PAGE_RESULT_LIMIT): LengthAwarePaginator
    {
        $query = Portfolio::query()
            ->visible()
            ->whereHas('attachments')
            ->whereHas('user', function ($query) {
                $query->whereNull('account_deleted_at')
                    ->when(config('moawen.home_requires_kyc'), fn ($query) => $query->whereHas('kycs', function ($query) {
                        $query->where('status', KycStatusEnum::APPROVED->value);
                    }));
            })
            ->withCount('favorites')
            ->with(['category', 'subCategory', 'attachments', 'skills', 'skills.skill', 'user', 'user.avatar', 'user.category', 'user.roles']);

        if (!empty($filters['category'])) {
            $query->where('category_id', Category::query()->where('uuid', $filters['category'])->value('id') ?? 0);
        }

        if (!empty($filters['sub_category'])) {
            $query->where('sub_category_id', SubCategory::query()->where('uuid', $filters['sub_category'])->value('id') ?? 0);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $query->where(function ($q) use ($like) {
                $q->where('title', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like))
                    ->orWhereHas('skills.skill', fn ($s) => $s->where('title_ar', 'like', $like)->orWhere('title_en', 'like', $like));
            });
        }

        if (($filters['sort'] ?? 'popular') === 'latest') {
            $query->orderByDesc('created_at');
        } else {
            $query->orderByDesc('favorites_count')->orderByDesc('created_at');
        }

        return $query->paginate($perPage);
    }
}
