<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Api\BaseApiController;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Unread count, mark as read and push device registration.
 */
class NotificationController extends BaseApiController
{
    /**
     * GET user/notifications/unread-count
     */
    public function unreadCount(Request $request): JsonResponse
    {
        return $this->jsonSuccess(['unread_count' => $this->unread($request->user())]);
    }

    /**
     * POST user/notifications/read  {id?}
     * With an id: marks that notification as read. Without: marks all as read.
     */
    public function markRead(Request $request): JsonResponse
    {
        $request->validate(['id' => ['nullable', 'string', 'max:64']]);

        $query = Notification::query()
            ->where('user_id', $request->user()->getAttribute('id'))
            ->where('seen', false);

        if ($request->filled('id')) {
            $query->where('uuid', $request->input('id'));
        }

        $query->update(['seen' => true]);

        return $this->jsonSuccess(['unread_count' => $this->unread($request->user())]);
    }

    /**
     * POST user/devices  {fcm_token, platform?}
     * Call after login and whenever Firebase refreshes the token.
     */
    public function registerDevice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fcm_token' => ['required', 'string', 'max:255'],
            'platform' => ['nullable', 'string', 'in:android,ios,web'],
        ]);

        UserDevice::register($request->user(), $data['fcm_token'], $data['platform'] ?? null);

        return $this->jsonSuccess([], __('Device registered'));
    }

    /**
     * DELETE user/devices  {fcm_token}  (also POST user/devices/remove)
     * Call on logout so the device stops receiving this account's notifications.
     */
    public function removeDevice(Request $request): JsonResponse
    {
        $data = $request->validate(['fcm_token' => ['required', 'string', 'max:255']]);

        $user = $request->user();
        UserDevice::query()->where('user_id', $user->getAttribute('id'))->where('token', $data['fcm_token'])->delete();
        if ($user->fcm_token === $data['fcm_token']) {
            $user->forceFill(['fcm_token' => null])->saveQuietly();
        }

        return $this->jsonSuccess([], __('Device removed'));
    }

    private function unread(User $user): int
    {
        return Notification::query()->where('user_id', $user->getAttribute('id'))->where('seen', false)->count();
    }
}
