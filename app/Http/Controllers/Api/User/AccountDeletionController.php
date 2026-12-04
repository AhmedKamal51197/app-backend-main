<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\Api\User\DeleteAccountRequest;
use App\Services\User\AccountDeletionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;

/**
 * Account deletion by the user (see AccountDeletionService).
 *
 * GET    /user/account/deletion-check  can the account be deleted now, and why not
 * DELETE /user/account                 { password, reason? } closes the account
 */
class AccountDeletionController extends BaseApiController
{
    public function __construct(protected AccountDeletionService $service)
    {
    }

    public function check(): JsonResponse
    {
        $blockers = $this->service->blockers(request()->user());

        return $this->jsonSuccessWithStrings([
            'can_delete' => empty($blockers),
            'blockers' => $blockers,
            'grace_days' => AccountDeletionService::GRACE_DAYS,
        ]);
    }

    public function destroy(DeleteAccountRequest $request): JsonResponse
    {
        $user = $request->user();

        if (!Hash::check($request->input('password'), $user->getAttribute('password'))) {
            return $this->jsonError(__('The password is incorrect'), 422);
        }

        $blockers = $this->service->blockers($user);

        if (!empty($blockers)) {
            return response()->json([
                'error' => true,
                'message' => $blockers[0]['message'],
                'data' => ['blockers' => $blockers],
            ], 409);
        }

        $this->service->delete($user, $request->input('reason'));

        return $this->jsonSuccess([], __('Your account has been deleted'));
    }
}
