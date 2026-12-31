<?php

namespace App\Http\Resources\Admin\Receipt;

use App\Http\Resources\Admin\User\UserMiniResource;
use App\Models\Wallet;
use App\Services\Payment\TapService;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The receipt of a deposit row: a wallet credit or a top-up that is not paid
 */
class DepositReceiptResource extends JsonResource
{
    public function toArray($request): array
    {
        $receipt = $this->resource instanceof Wallet ? $this->receipt : null;
        $updatedAt = $receipt?->updated_at ?? $this->updated_at;
        $createdAt = $receipt?->created_at ?? $this->created_at;

        return [
            'id' => $receipt?->uuid ?? $this->uuid,
            'amount' => round($receipt?->amount ?? $this->credit ?? $this->amount ?? 0, 2),
            // processing | completed | rejected
            'status' => $this->deposit_status,
            'reason' => $this->deposit_status === 'rejected' ? TapService::failureReason($this->gateway_status) : null,
            'payment_method' => $this->payment_gateway ?? $this->referencable?->payment_gateway ?? null,
            'balance_before' => $this->balance_before,
            'balance_after' => $this->balance_after,
            'user' => UserMiniResource::make($this->user),
            'created_at' => $createdAt?->format('Y-m-d H:i:s'),
            'created_at_iso' => $createdAt?->toIso8601String(),
            'updated_at' => $updatedAt?->format('Y-m-d H:i:s'),
            'updated_at_iso' => $updatedAt?->toIso8601String(),
        ];
    }
}
