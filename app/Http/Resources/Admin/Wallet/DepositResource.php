<?php

namespace App\Http\Resources\Admin\Wallet;

use App\Http\Resources\Admin\User\UserMiniResource;
use App\Http\Resources\Api\User\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defines the deposit resource
 */
class DepositResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->uuid,
            'user' => UserResource::make($this->whenLoaded('user')),
            'balance_before' => $this->balance_before,
            'credit_amount' => round($this->credit ?? $this->amount ?? 0, 2),
            'balance_after' => round($this->balance_after ?? 0, 2),
            'payment_method' => $this->payment_gateway ?? $this->referencable?->payment_gateway ?? null,
            // processing | completed | rejected
            'status' => $this->deposit_status ?? 'completed',
            'reason' => ($this->deposit_status ?? null) === 'rejected' ? \App\Services\Payment\TapService::failureReason($this->gateway_status) : null,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
        ];
    }
}
