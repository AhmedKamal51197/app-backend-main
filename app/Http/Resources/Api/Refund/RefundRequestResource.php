<?php

namespace App\Http\Resources\Api\Refund;

use App\Enums\OrderStatusEnum;
use App\Enums\RefundRequestStatusEnum;
use App\Models\Order;
use App\Models\Project;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One refund in the client's wallet ("Refund operations" tab).
 *
 * status:
 *   under_review  the cancellation is waiting for the admin team
 *   processing    the cancellation was approved, the money is being returned
 *   transferred   the money was returned
 *   rejected      the cancellation / refund was rejected (see reason)
 */
class RefundRequestResource extends JsonResource
{
    public function toArray($request): array
    {
        $order = $this->refundable instanceof Order ? $this->refundable : null;
        $orderable = $order?->orderable;
        $status = $this->publicStatus($order);

        return [
            'id' => $this->uuid,
            'amount' => (float) $this->amount,
            'status' => $status,
            'status_label' => __('refund_status_' . $status),
            'reason' => $this->status === RefundRequestStatusEnum::REJECTED->value ? ($this->rejection_reason ?? $this->reason) : null,
            'title' => $orderable instanceof Project ? $orderable->title : ($orderable?->service?->title ?? $orderable?->title),
            'type' => $orderable instanceof Project ? 'project' : 'service',
            'order_id' => $order?->uuid,
            'project_id' => $orderable instanceof Project ? $orderable->uuid : null,
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'transferred_at_iso' => $this->status === RefundRequestStatusEnum::APPROVED->value ? $this->released_at?->toIso8601String() : null,
        ];
    }

    private function publicStatus(?Order $order): string
    {
        return match ($this->status) {
            RefundRequestStatusEnum::APPROVED->value => 'transferred',
            RefundRequestStatusEnum::REJECTED->value => 'rejected',
            default => in_array($order?->status, [OrderStatusEnum::CANCELLED->value, OrderStatusEnum::REFUNDED->value], true)
                ? 'processing'
                : 'under_review',
        };
    }
}
