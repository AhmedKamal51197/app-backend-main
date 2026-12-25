<?php

namespace App\Services\RefundRequest;

use App\Services\Notification\UserNotifier;
use App\Enums\RefundRequestStatusEnum;
use App\Events\LogExceptionEvent;
use App\Models\RefundRequest;
use Exception;
use Illuminate\Support\Facades\DB;

/**
 * Admin actions on refund requests. The actual money movement is handled
 * manually by the admin (bank transfer); these actions record the in-system
 * confirmation (approve) or the rejection with a reason.
 */
class RefundRequestService
{
    /**
     * Approve a refund request (confirm the manual refund was done).
     *
     * @param RefundRequest $refundRequest
     *
     * @return RefundRequest
     *
     * @throws Exception
     */
    public function approve(RefundRequest $refundRequest): RefundRequest
    {
        DB::beginTransaction();
        try {
            $status = RefundRequest::query()->whereKey($refundRequest->getKey())->lockForUpdate()->toBase()->value('status');
            if ($status !== RefundRequestStatusEnum::PENDING->value) {
                throw new Exception(__('This request was already processed'));
            }

            $refundRequest->update([
                'status' => RefundRequestStatusEnum::APPROVED->value,
                'released_at' => now(),
            ]);

            $this->notifyClient($refundRequest, 'refund_approved');

            DB::commit();

            return $refundRequest;
        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Reject a refund request, storing the admin's reason.
     *
     * @param RefundRequest $refundRequest
     * @param string|null $reason
     *
     * @return RefundRequest
     *
     * @throws Exception
     */
    public function reject(RefundRequest $refundRequest, ?string $reason = null): RefundRequest
    {
        DB::beginTransaction();
        try {
            $status = RefundRequest::query()->whereKey($refundRequest->getKey())->lockForUpdate()->toBase()->value('status');
            if ($status !== RefundRequestStatusEnum::PENDING->value) {
                throw new Exception(__('This request was already processed'));
            }

            $refundRequest->update([
                'status' => RefundRequestStatusEnum::REJECTED->value,
                'reason' => $reason !== null && $reason !== '' ? $reason : $refundRequest->reason,
            ]);

            $this->notifyClient($refundRequest, 'refund_rejected', $reason);

            DB::commit();

            return $refundRequest;
        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Tell the client who paid the order about the refund decision.
     */
    private function notifyClient(RefundRequest $refundRequest, string $type, ?string $reason = null): void
    {
        $order = $refundRequest->refundable;
        if (!$order instanceof \App\Models\Order) {
            return;
        }

        $orderable = $order->orderable;

        UserNotifier::send($order->seeker, $type, [
            'amount' => $refundRequest->getAttribute('amount'),
            'title' => $orderable->service->title ?? $orderable->title ?? '',
            'reason' => $reason,
        ], [
            'order_id' => $order->getAttribute('uuid'),
            'refund_id' => $refundRequest->getAttribute('uuid'),
        ], $type . ':' . $refundRequest->getAttribute('uuid'));
    }
}
