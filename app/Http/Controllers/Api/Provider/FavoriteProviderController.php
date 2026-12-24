<?php

namespace App\Http\Controllers\Api\Provider;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Resources\Api\User\UserMiniResource;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Favourite freelancers (Favourites > Freelancers tab).
 */
class FavoriteProviderController extends BaseApiController
{
    /**
     * GET providers/favorites
     */
    public function index(Request $request): JsonResponse
    {
        $users = $request->user()->favoriteUsers()
            ->whereNull('account_deleted_at')
            ->with(['avatar', 'roles', 'category'])
            ->withCount('publishedServices')
            ->orderByDesc('favorite_users.created_at')
            ->paginate((int) $request->input('limit', Setting::PAGE_RESULT_LIMIT));

        $users->getCollection()->each->setAttribute('is_favorited', true);

        return $this->jsonSuccess(UserMiniResource::collection($users));
    }

    /**
     * POST providers/{user}/toggle-favorite
     */
    public function toggle(Request $request, User $user): JsonResponse
    {
        $me = $request->user();
        if ((int) $me->id === (int) $user->id) {
            return $this->jsonError(__('You cannot add yourself to favorites'));
        }

        $result = $me->favoriteUsers()->toggle([$user->id]);
        $isFavorite = !empty($result['attached']);

        return $this->jsonSuccess(
            ['is_favorite' => $isFavorite],
            $isFavorite ? __('Added to favorites') : __('Removed from favorites')
        );
    }
}
