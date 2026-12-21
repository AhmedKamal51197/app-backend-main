<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Api\BaseApiController;
use App\Models\UserPaymentCard;
use App\Services\Payment\TapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The user's cards saved at Tap: list and delete. Cards are saved while paying
 * (save_card) and used by sending card_id to any checkout endpoint.
 */
class PaymentCardController extends BaseApiController
{
    public function __construct(protected TapService $tap)
    {
    }

    /**
     * GET user/payment-cards
     */
    public function index(Request $request): JsonResponse
    {
        $enabled = $this->tap->savedCardsEnabled();

        $cards = !$enabled ? collect() : UserPaymentCard::query()
            ->where('user_id', $request->user()->getAttribute('id'))
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (UserPaymentCard $card) => [
                'id' => $card->uuid,
                'brand' => $card->brand,
                'last_four' => $card->last_four,
                'first_six' => $card->first_six,
                'exp_month' => $card->exp_month,
                'exp_year' => $card->exp_year,
                'is_expired' => $card->isExpired(),
                'last_used_at_iso' => $card->last_used_at?->toIso8601String(),
            ])
            ->values();

        return $this->jsonSuccess([
            'enabled' => $enabled,
            'cards' => $cards,
        ]);
    }

    /**
     * DELETE user/payment-cards/{card}  (also POST user/payment-cards/{card}/delete)
     */
    public function destroy(Request $request, string $card): JsonResponse
    {
        $saved = UserPaymentCard::query()
            ->where('uuid', $card)
            ->where('user_id', $request->user()->getAttribute('id'))
            ->first();

        if (!$saved) {
            return $this->jsonError(__('The selected card was not found'), 404);
        }

        $this->tap->deleteSavedCard($saved);

        return $this->jsonSuccess([], __('Card deleted'));
    }
}
