<?php

namespace App\Http\Controllers\Api\User;

use App\Exceptions\OtpException;
use App\Http\Controllers\Api\BaseApiController;
use App\Services\User\EmailChangeService;
use App\Http\Requests\Api\User\ChangeAvatarRequest;
use App\Http\Requests\Api\User\ChangePasswordRequest;
use App\Http\Requests\Api\User\EditProfileRequest;
use App\Http\Requests\Api\User\EditUserCategoryRequest;
use App\Http\Requests\Api\Wallet\StoreWalletRequest;
use App\Http\Resources\Api\Home\HomeResource;
use App\Http\Resources\Api\Notification\NotificationResource;
use App\Http\Resources\Api\User\UserResource;
use App\Models\Setting;
use App\Services\User\UserService;
use App\Services\Checkout\CheckoutService;
use App\Services\Wallet\WalletService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * A class defines the user controller
 */
class UserController extends BaseApiController
{
    /**
     * Load the service
     *
     * @param UserService $service
     */
    public function __construct(protected UserService $service)
    {
    }

    /**
     * Get User Information
     *
     * @return JsonResponse
     */
    public function profile(): JsonResponse
    {
        $user = request()->user();

        $user->load([
            'category',
            'subCategory',
            'country',
            'userSubCategories', 'userSubCategories.subCategory',
            'userSkills', 'userSkills.skill',
            'userCertificates', 'userCertificates.certificate',
            'avatar',
            'bankAccount',
            'paypal',
            'educations', 'educations.educationDegree', 'educations.image',
            'portfolios', 'portfolios.attachments',
            'services', 'services.attachments'
        ]);

        return $this->jsonSuccess(UserResource::make($user));
    }

    /**
     * Notifications Request
     *
     * @param Request $request
     *
     * @return JsonResponse
     */
    public function notifications(Request $request): JsonResponse
    {
        $perPage = (int) $request->input('limit', Setting::PAGE_RESULT_LIMIT);

        // Guest: same response shape, a welcome message and invitations to join.
        $notifications = request()->user()
            ? $this->service->notifications(request()->user(), $perPage, $request->input('mark_seen', '1') !== '0')
            : self::guestNotifications(max($perPage, 1));

        return $this->jsonSuccess(NotificationResource::collection($notifications));
    }

    /**
     * Notifications shown to a visitor who has no account yet (not stored).
     * data.action tells the app which screen to open: register | register_freelancer | services.
     */
    private static function guestNotifications(int $perPage): \Illuminate\Pagination\LengthAwarePaginator
    {
        $items = [
            ['guest-welcome', 'Welcome to Moawen', 'Discover services and talented freelancers, and create your free account to start your first project.', 'register'],
            ['guest-join-client', 'Have a project in mind?', 'Create an account and post your project for free, and receive offers from qualified freelancers.', 'register'],
            ['guest-join-freelancer', 'Join us as a freelancer', 'Offer your services and skills on Moawen and start earning from your work.', 'register_freelancer'],
            ['guest-browse-services', 'Services ready to order', 'Browse the services available on Moawen and find what suits your needs.', 'services'],
        ];

        $now = now();
        $notifications = collect($items)->map(function (array $item, int $i) use ($now) {
            $notification = new \App\Models\Notification();
            $notification->setRawAttributes([
                'uuid' => $item[0],
                'title' => __($item[1]),
                'body' => __($item[2]),
                'important' => false,
                'seen' => false,
                'reference' => null,
                'reference_id' => null,
                'type' => 'guest',
                'data' => json_encode(['action' => $item[3]]),
                'created_at' => $now->copy()->subMinutes($i)->format('Y-m-d H:i:s'),
                'updated_at' => $now->copy()->subMinutes($i)->format('Y-m-d H:i:s'),
            ]);

            return $notification;
        });

        return new \Illuminate\Pagination\LengthAwarePaginator($notifications->take($perPage)->values(), $notifications->count(), $perPage, 1);
    }

    /**
     * Change avatar
     *
     * @param ChangeAvatarRequest $request
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function changeProfilePicture(ChangeAvatarRequest $request): JsonResponse
    {
        $user = $this->service->changeProfilePhoto(request()->user(), $request->validated());

        return $this->jsonSuccess(UserResource::make($user));
    }

    /**
     * Edit profile request
     *
     * @param EditProfileRequest $request
     *
     * @return JsonResponse
     */
    public function editProfile(EditProfileRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = $this->service->editProfile(request()->user(), $data);
        $message = '';

        // A different email is not saved yet: a code goes to the new address first.
        if (!empty($data['email']) && $data['email'] !== mb_strtolower((string) $user->getAttribute('email'))) {
            try {
                app(EmailChangeService::class)->request($user, $data['email']);
                $message = __('We sent a code to your new email, confirm it to finish the change');
            } catch (OtpException $exception) {
                return $this->jsonErrorWithData($exception->getMessage(), $exception->data(), $exception->getCode());
            }
        }

        return $this->jsonSuccess(UserResource::make($user->fresh(['avatar', 'country'])), $message);
    }

    /**
     * Edit user category request
     *
     * @param EditUserCategoryRequest $request
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function editCategory(EditUserCategoryRequest $request): JsonResponse
    {
        $user = $this->service->editCategory(request()->user(), $request->validated());

        return $this->jsonSuccess(UserResource::make($user));
    }

    /**
     * User wallet
     *
     * @param StoreWalletRequest $request
     *
     * @return JsonResponse
     */
    public function storeWallet(StoreWalletRequest $request, CheckoutService $checkoutService): JsonResponse
    {
        // The balance is credited only after the payment is confirmed, never up front.
        $checkout = $checkoutService->walletCheckout(request()->user(), $request->validated());

        return $this->jsonSuccess($checkout, __('Checkout Added successfully'));
    }

    /**
     * Seeker home
     *
     * @return JsonResponse
     */
    public function home(): JsonResponse
    {
        return $this->jsonSuccess(HomeResource::make($this->service->home(4)));
    }

    /**
     * Change Password Request
     *
     * @param ChangePasswordRequest $request
     *
     * @return JsonResponse
     */
    public function editPassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = request()->user();
        // Check if the old password matches the one stored in the database
        if (!Hash::check($request->old_password, $user->password)) {
            return $this->jsonError(
                __('The old password is incorrect'),
            );
        }

        $this->service->changePassword(request()->user(), $request->validated());

        return $this->jsonSuccess([], __('Password Changed Successfully'));
    }
}
