<?php

namespace App\Http\Controllers\Api\Wallet;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Resources\Api\Wallet\WalletResource;
use App\Models\Setting;
use App\Services\Wallet\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A class defines the MyFatooraController controller
 */
class WalletController extends BaseApiController
{
    /**
     * The Location service
     *
     * @var WalletService
     */
    protected WalletService $walletService;

    /**
     * Call the service
     *
     * @param WalletService $walletService
     */
    public function __construct(WalletService $walletService)
    {
        $this->walletService = $walletService;
    }
    /**
     * List of the system Customer
     *
     * @param Request $request
     *
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $user = request()->user();


        $wallets = $user->wallets()->paginate($request->input('limit', Setting::PAGE_RESULT_LIMIT));
        $wallets->getCollection()->transform(function ($wallet) {
            return WalletResource::make($wallet);
        });
        return $this->jsonSuccess([
            'wallets' => $wallets,
            'summary' => $this->walletService->getSummary($user),
        ]);
    }

    /**
     * Refunds of the orders I paid, newest first (?status=under_review|processing|transferred|rejected).
     */
    public function refunds(Request $request): JsonResponse
    {
        $user = request()->user();

        $refunds = \App\Models\RefundRequest::query()
            ->where('refundable_type', \App\Models\Order::class)
            ->whereIn('refundable_id', \App\Models\Order::query()->select('id')->where('seeker_id', $user->id))
            ->with(['refundable.orderable'])
            ->orderByDesc('id')
            ->get();

        $items = \App\Http\Resources\Api\Refund\RefundRequestResource::collection($refunds)->resolve($request);
        if ($status = $request->input('status')) {
            $items = array_values(array_filter($items, fn ($item) => $item['status'] === $status));
        }

        return $this->jsonSuccess($items);
    }

    /**
     * Get the authenticated user's wallet balance
     *
     * @return JsonResponse
     */
    public function getbalance(): JsonResponse
    {
        $walletBalance = auth()->user()->walletBalance();

        return $this->jsonSuccess($walletBalance);
    }
}
