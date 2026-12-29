<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\Api\User\SwitchRoleRequest;
use App\Http\Resources\Api\User\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * "Join us as a freelancer / as a client" in the settings: the same account uses the other side
 * of the app. The first time it joins that side, afterwards it only switches.
 */
class SwitchRoleController extends BaseApiController
{
    public function __invoke(SwitchRoleRequest $request): JsonResponse
    {
        $role = $request->validated()['role'];
        $user = $request->user();

        // dashboard accounts are not app users
        if (!$user->hasAnyRole(['seeker', 'provider']) || $user->roles()->where('allowed_user', false)->exists()) {
            return $this->jsonError(__('This action is not allowed'), 403);
        }

        $joined = !$user->hasRole($role);

        DB::transaction(function () use ($user, $role, $joined) {
            if ($joined) {
                $user->assignRole($role);
            }
            $user->forceFill(['active_role' => $role])->save();
        });

        $user->load(['category', 'subCategory', 'country', 'roles']);

        return $this->jsonSuccess([
            // true = first time on this side: show its profile steps
            'joined' => $joined,
            'user' => UserResource::make($user),
        ], $role === 'provider' ? __('You are now using your freelancer account') : __('You are now using your client account'));
    }
}
