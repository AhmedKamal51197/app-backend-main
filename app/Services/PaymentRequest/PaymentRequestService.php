<?php

namespace App\Services\PaymentRequest;

use App\Services\Notification\UserNotifier;
use App\Enums\PaymentRequestStatusEnum;
use App\Events\LogExceptionEvent;
use App\Models\PaymentRequest;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\Payments\PaymentRequestAddedNotification;
use App\Notifications\Payments\PaymentRequestApprovedNotification;
use App\Notifications\Payments\PaymentRequestRejectedNotification;
use App\Notifications\Receipts\PaymentReceiptNotification;
use App\Notifications\Wallet\WalletCreditNotification;
use App\Notifications\Wallet\WalletDebitNotification;
use App\Services\Receipt\ReceiptService;
use App\Services\Setting\SettingService;
use App\Services\Wallet\WalletService;
use Exception;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * A class defines the Payment Request service
 */
class PaymentRequestService
{
    /**
     * Index the payment-requests
     *
     * @param int $perPage
     *
     * @return LengthAwarePaginator
     */
    public function index(int $perPage = Setting::PAGE_RESULT_LIMIT): LengthAwarePaginator
    {
        return PaymentRequest::query()
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    /**
     * Index the payment-requests by status
     *
     * @param string $status
     * @param int $perPage
     *
     * @return LengthAwarePaginator
     */
    public function indexByStatus(string $status, int $perPage = Setting::PAGE_RESULT_LIMIT): LengthAwarePaginator
    {
        return PaymentRequest::query()
            ->orderByDesc('created_at')
            ->where('status', '=', $status)
            ->paginate($perPage);
    }

    /**
     * Index the user payment requests
     *
     * @param User $user
     * @param int $perPage
     *
     * @return LengthAwarePaginator
     */
    public static function userPaymentRequests(User $user, int $perPage = Setting::PAGE_RESULT_LIMIT): LengthAwarePaginator
    {
        return PaymentRequest::query()
            ->orderByDesc('created_at')
            ->where('user_id', '=', $user->getAttribute('id'))
            ->paginate($perPage);
    }

    /**
     * Accept the Payment Request
     *
     * @param PaymentRequest $paymentRequest
     *
     * @return PaymentRequest
     *
     * @throws Exception
     */
    public function accept(PaymentRequest $paymentRequest): PaymentRequest
    {
        DB::beginTransaction();
        try {
            // two clicks at once must not decide (and pay) twice
            $status = PaymentRequest::query()->whereKey($paymentRequest->getKey())->lockForUpdate()->value('status');
            if ($status !== PaymentRequestStatusEnum::PENDING->value) {
                throw new Exception(__('This request was already processed'));
            }

            $paymentRequest->update([
                'status' => PaymentRequestStatusEnum::APPROVED->value,
            ]);

            ReceiptService::createReceipt(
                $paymentRequest->user,
                $paymentRequest->amount,
                $paymentRequest
            );

            UserNotifier::send($paymentRequest->user, 'withdrawal_approved',
                ['amount' => $paymentRequest->getAttribute('amount')],
                ['withdrawal_id' => $paymentRequest->getAttribute('uuid')],
                'withdrawal_approved:' . $paymentRequest->getAttribute('uuid'));

            $paymentRequest->user->notify(new PaymentReceiptNotification(
                name: $paymentRequest->user->name,
                amount: $paymentRequest->amount,
                date: now()->format('Y-m-d H:i:s')
            ));

            DB::commit();

            return $paymentRequest;

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Reject the Payment Request
     *
     * @param PaymentRequest $paymentRequest
     *
     * @return PaymentRequest
     *
     * @throws Exception
     */
    public function reject(PaymentRequest $paymentRequest, ?string $notes = null): PaymentRequest
    {
        DB::beginTransaction();
        try {
            // two clicks at once must not decide (and pay) twice
            $status = PaymentRequest::query()->whereKey($paymentRequest->getKey())->lockForUpdate()->value('status');
            if ($status !== PaymentRequestStatusEnum::PENDING->value) {
                throw new Exception(__('This request was already processed'));
            }

            $paymentRequest->update([
                'status' => PaymentRequestStatusEnum::REJECTED->value,
                'notes' => $notes !== null && $notes !== '' ? $notes : $paymentRequest->notes,
            ]);

            WalletService::createWallet($paymentRequest->user, 0, $paymentRequest->getAttribute('amount'), __('Payment Request Rejected'), $paymentRequest);

            UserNotifier::send($paymentRequest->user, 'withdrawal_rejected',
                ['amount' => $paymentRequest->getAttribute('amount'), 'reason' => $notes],
                ['withdrawal_id' => $paymentRequest->getAttribute('uuid')],
                'withdrawal_rejected:' . $paymentRequest->getAttribute('uuid'));

            DB::commit();

            return $paymentRequest;

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Create payment request
     *
     * @param User $user
     * @param array $data
     *
     * @return PaymentRequest
     *
     * @throws Exception
     */
    public function store(User $user, array $data): PaymentRequest
    {
        DB::beginTransaction();
        try {
            // one withdrawal at a time per user, against the balance as it is now
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            if ($user->walletBalance() < (float) $data['amount']) {
                throw new Exception(__('No sufficient wallet balance'));
            }

            // The freelancer bears the transfer fee: the wallet is debited by the
            // gross amount and net_amount is what is actually sent to the bank.
            $fee = SettingService::calculateWithdrawalFee((float) $data['amount']);
            $netAmount = round((float) $data['amount'] - $fee, 2);

            $paymentRequest = PaymentRequest::create([
                'user_id' => $user->getAttribute('id'),
                'status' => PaymentRequestStatusEnum::PENDING->value,
                'amount' => $data['amount'],
                'fee' => $fee,
                'net_amount' => $netAmount,
                'notes' => $data['notes'] ?? null,
            ]);

            WalletService::createWallet($user, $data['amount'], 0, __('Payment Request'), $paymentRequest);

            $paymentRequest->user->notify(new PaymentRequestAddedNotification($paymentRequest->getAttribute('amount')));

            $user->notify(new WalletDebitNotification($paymentRequest->getAttribute('amount')));

            DB::commit();

            return $paymentRequest;

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }
}
