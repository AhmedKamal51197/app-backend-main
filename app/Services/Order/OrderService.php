<?php

namespace App\Services\Order;

use App\Models\Proposal;
use App\Actions\Attachments\StoreAttachmentAction;
use App\Actions\Files\GuessFileTypeAction;
use App\Actions\Notification\NotificationAction;
use App\Enums\AttachmentStorageEnum;
use App\Enums\NotificationReferenceEnum;
use App\Enums\OrderStatusEnum;
use App\Enums\ProjectStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\RefundRequestStatusEnum;
use App\Enums\ServiceTypeEnum;
use App\Events\LogExceptionEvent;
use App\Models\Chat;
use App\Models\Commission;
use App\Models\CommissionSetting;
use App\Models\Order;
use App\Models\OrderHistory;
use App\Models\PaymentGateway\PaymentGatewayCheckout;
use App\Models\Project;
use App\Models\Rate;
use App\Models\RefundRequest;
use App\Models\Service;
use App\Models\ServicePackage;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\Receipts\PaymentReceiptNotification;
use App\Notifications\Wallet\WalletCreditNotification;
use App\Services\Notifications\OrderNotificationService;
use App\Services\Receipt\ReceiptService;
use App\Services\Wallet\WalletService;
use Exception;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Services\Project\ProjectService;

/**
 * A class defines the order service
 */
class OrderService
{
    /**
     * Load the project service
     */
    public function __construct(protected ProjectService $projectService)
    {
    }
    /**
     * Index the orders
     *
     * @param User $user
     * @param int $perPage
     *
     * @return LengthAwarePaginator
     */
    public function index(User $user, int $perPage = Setting::PAGE_RESULT_LIMIT): LengthAwarePaginator
    {
        return Order::query()
            // both parties and the service (or project) for the order cards
            ->with([
                'category', 'subCategory', 'seeker.avatar', 'provider.avatar',
                'orderable' => fn ($morph) => $morph->morphWith([
                    ServicePackage::class => ['service.attachments'],
                ]),
            ])
            ->orderByDesc('created_at')
            ->forUser($user)
            // a freelancer sees a renewed order once
            ->where(fn ($query) => $query->where('main_order', 1)->orWhere('seeker_id', $user->getAttribute('id')))
            ->paginate($perPage);
    }

    /**
     * Index the orders
     *
     * @param User $user
     * @param int $perPage
     *
     * @return array
     */
    public function seekerOrders(User $user, int $perPage = Setting::PAGE_RESULT_LIMIT): array
    {
        $partTime = Order::query()
            ->forUser($user)
            ->whereHasMorph(
                'orderable',
                [ServicePackage::class],
                function ($query) {
                    $query->withTrashed()->whereHas('service', function ($q) {
                        $q->where('type', ServiceTypeEnum::PART_TIME->value);
                    });
                }
            )
            ->with(['orderable', 'orderable.service', 'orderable.service.attachments', 'seeker', 'provider', 'category', 'subCategory'])
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $oneTime = Order::query()
            ->forUser($user)
            ->whereHasMorph(
                'orderable',
                [ServicePackage::class],
                function ($query) {
                    $query->withTrashed()->whereHas('service', function ($q) {
                        $q->where('type', ServiceTypeEnum::ONE_TIME->value);
                    });
                }
            )
            ->with(['orderable', 'orderable.service', 'orderable.service.attachments', 'seeker', 'provider', 'category', 'subCategory'])
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return [
            'part_time' => $partTime,
            'one_time' => $oneTime
        ];
    }

    /**
     * Store prooject as order
     *
     * @param PaymentGatewayCheckout $checkout
     * @param Project $project
     * @param User $seeker
     *
     * @return Order
     *
     * @throws Exception
     */
    public function storeProject(PaymentGatewayCheckout $checkout, Project $project, User $seeker): Order
    {
        DB::beginTransaction();
        try {

            $walletCredit = WalletService::createWallet($checkout->user, 0, $checkout->amount, __('Payment Transaction To Website'), $checkout);
            ReceiptService::createReceipt($checkout->user, $checkout->amount, $walletCredit);

            $commissionSetting = CommissionSetting::where([
                'key' => 'seeker',
            ])->first();
            // The proposal paid for (newer checkouts carry it), else the one chosen before paying.
            $proposal = $checkout->proposal_id
                ? Proposal::with('user')->find($checkout->proposal_id)
                : $project->selectedProposal;

            if (!$proposal || (int) $proposal->project_id !== (int) $project->id) {
                throw new Exception(__('No selected proposal found for this project'));
            }

            // Paid: the freelancer is hired now (accepted / rejected + notifications).
            app(ProjectService::class)->hireAfterPayment($project, $proposal);
            // the price the client paid for, not the current one
            $price = (float) ($checkout->base_price ?? $proposal->price);
            $order = Order::create([
                'price' => $price,
                'paid_amount' => $checkout->amount,
                'seeker_commissions' => round($commissionSetting->value * $price, 2),
                'code' => '123456',
                'orderable_id' => $project->getAttribute('id'),
                'orderable_type' => Project::class,
                // paid = active, the freelancer doesn't have to accept it
                'status' => OrderStatusEnum::IN_PROGRESS->value,
                'approved_at' => now(),
                'seeker_id' => $seeker->getAttribute('id'),
                'provider_id' => $proposal->user_id,
                'category_id' =>  $project->category_id,
                'sub_category_id' =>  $project->sub_category_id,
                'time' => $proposal->time,
            ]);
            $this->projectService->updateStatusWhenApproved($project);

            // Link existing chat to this order if exists
            $existingChat = Chat::where('chattable_type', Project::class)
                ->where('chattable_id', $project->id)
                ->whereHas('participants', function ($q) use ($seeker) {
                    $q->where('user_id', $seeker->id);
                })
                ->whereHas('participants', function ($q) use ($proposal) {
                    $q->where('user_id', $proposal->user_id);
                })
                ->whereNull('order_id')
                ->first();

            if ($existingChat) {
                $existingChat->update(['order_id' => $order->id]);
            }

            Commission::create([
                'title' => 'Order seeker commissions',
                'amount' => round($commissionSetting->value * $price, 2),
                'payable_id' => $order->getAttribute('id'),
                'payable_type' => Order::class,
            ]);

            WalletService::createWallet($checkout->user, $checkout->amount, 0, __('Payment Order'), $checkout);




            DB::commit();

            (new OrderNotificationService())->newOrder($order, (float) $checkout->amount);

            $checkout->user->notify(new PaymentReceiptNotification(
                name: $checkout->user->name,
                amount: $checkout->amount,
                date: now()->format('Y-m-d H:i:s')
            ));

            return $order;

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Store new order
     *
     * @param PaymentGatewayCheckout $checkout
     * @param ServicePackage $servicePackage
     * @param User $seeker
     *
     * @return Order
     *
     * @throws Exception
     */
    public function store(PaymentGatewayCheckout $checkout, ServicePackage $servicePackage, User $seeker): Order
    {
        DB::beginTransaction();
        try {

            $walletCredit = WalletService::createWallet($checkout->user, 0, $checkout->amount, __('Payment Transaction To Website'), $checkout);
            ReceiptService::createReceipt($checkout->user, $checkout->amount, $walletCredit);

            $commissionSetting = CommissionSetting::where([
                'key' => 'seeker',
            ])->first();

            $seekerId = $seeker->getAttribute('id');
            $providerId = $servicePackage->service->user_id;

            // the price the client paid for, not the current one
            $price = (float) ($checkout->base_price ?? $servicePackage->price);
            $order = Order::create(($checkout->extras ? ['extras' => $checkout->extras] : []) + [
                'price' => $price,
                'paid_amount' => $checkout->amount,
                'seeker_commissions' => round($commissionSetting->value * $price, 2),
                'code' => '123456',
                'orderable_id' => $servicePackage->getAttribute('id'),
                'orderable_type' => ServicePackage::class,
                // a paid service starts at once, the freelancer doesn't have to accept it
                'status' => OrderStatusEnum::IN_PROGRESS->value,
                'approved_at' => now(),
                'seeker_id' => $seekerId,
                'allowed_revisions' => $servicePackage->getAttribute('revisions'),
                'provider_id' => $providerId,
                'category_id' =>  $servicePackage->service->category_id,
                'sub_category_id' =>  $servicePackage->service->sub_category_id,
                'unlimited_revisions' => $servicePackage->getAttribute('unlimited_revisions')
            ]);

            // Link existing chat to this order if exists
            $existingChat = Chat::where('chattable_type', Service::class)
                ->where('chattable_id', $servicePackage->service->id)
                ->whereHas('participants', function ($q) use ($seekerId) {
                    $q->where('user_id', $seekerId);
                })
                ->whereHas('participants', function ($q) use ($providerId) {
                    $q->where('user_id', $providerId);
                })
                ->whereNull('order_id')
                ->first();

            if ($existingChat) {
                $existingChat->update(['order_id' => $order->id]);
            }

            Commission::create([
                'title' => 'Order seeker commissions',
                'amount' => round($commissionSetting->value * $price, 2),
                'payable_id' => $order->getAttribute('id'),
                'payable_type' => Order::class,
            ]);

            WalletService::createWallet($checkout->user, $checkout->amount, 0, __('Payment Order'), $checkout);




            DB::commit();

            (new OrderNotificationService())->newOrder($order, (float) $checkout->amount);

            $checkout->user->notify(new PaymentReceiptNotification(
                name: $checkout->user->name,
                amount: $checkout->amount,
                date: now()->format('Y-m-d H:i:s')
            ));

            return $order;

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * One time services
     *
     * @param User $user
     * @param int $perPage
     *
     * @return array
     */
    public function one_time(User $user, int $perPage = Setting::PAGE_RESULT_LIMIT): array
    {
        $statuses = [
            'approval_pending' => [OrderStatusEnum::APPROVAL_PENDING->value],
            'in_progress' => [
                OrderStatusEnum::IN_PROGRESS->value,
                OrderStatusEnum::RELEASE_PENDING->value,
                OrderStatusEnum::CANCEL_PENDING->value,
            ],
            'rejected' => [OrderStatusEnum::REJECTED->value],
            'completed' => [
                OrderStatusEnum::COMPLETED->value,
                OrderStatusEnum::RELEASED->value,
            ],
            'disputed' => [OrderStatusEnum::DISPUTED->value],
            'refunded' => [OrderStatusEnum::REFUNDED->value],
            'cancelled' => [OrderStatusEnum::CANCELLED->value],
            'revision' => [OrderStatusEnum::REVISION->value],
        ];

        return array_map(function ($statusList) use ($perPage, $user) {
            return $this->getOrdersByStatus($user, ServiceTypeEnum::ONE_TIME->value, $statusList, $perPage);
        }, $statuses);
    }

    /**
     * One time services
     *
     * @param User $user
     * @param int $perPage
     *
     * @return array
     */
    public function part_time(User $user, int $perPage = Setting::PAGE_RESULT_LIMIT): array
    {
        $statuses = [
            'in_progress' => [
                OrderStatusEnum::IN_PROGRESS->value,
                OrderStatusEnum::RELEASE_PENDING->value,
                OrderStatusEnum::CANCEL_PENDING->value,
                OrderStatusEnum::REVISION->value,
                OrderStatusEnum::DISPUTED->value,
                OrderStatusEnum::APPROVAL_PENDING->value,
            ],
            'previous' => [
                OrderStatusEnum::COMPLETED->value,
                OrderStatusEnum::RELEASED->value,
                OrderStatusEnum::CANCELLED->value,
                OrderStatusEnum::REJECTED->value,
                OrderStatusEnum::REFUNDED->value,
            ],
        ];

        return array_map(function ($statusList) use ($perPage, $user) {
            return $this->getOrdersByStatus($user, ServiceTypeEnum::PART_TIME->value, $statusList, $perPage);
        }, $statuses);
    }

    /**
     * Get order by status
     *
     * @param User $user
     * @param string $type
     * @param array $statuses
     * @param int $perPage
     *
     * @return LengthAwarePaginator
     */
    private function getOrdersByStatus(User $user, string $type, array $statuses, int $perPage): LengthAwarePaginator
    {
        return Order::query()
            ->whereIn('status', $statuses)
            ->whereHasMorph('orderable', [ServicePackage::class], function ($query) use ($type) {
                $query->whereHas('service', fn ($service) => $service->where('type', $type));
            })
            ->forUser($user)
            ->with([
                'seeker',
                'provider',
                'orderable',
                'orderable.service',
                'orderable.service.attachments',
                'category',
                'subCategory'
            ])
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    /**
     * Approve the order
     *
     * @param Order $order
     *
     * @return void
     *
     * @throws Exception
     */
    public function approve(Order $order): void
    {
        DB::beginTransaction();
        try {
            $this->lock($order, [OrderStatusEnum::APPROVAL_PENDING->value]);

            $order->update([
                'status' => OrderStatusEnum::IN_PROGRESS->value,
                'approved_at' => now()
            ]);

            if($order->orderable instanceof Project){
                $this->projectService->updateStatusWhenApproved($order->orderable);
            }

            (new OrderNotificationService())->approved($order);


            DB::commit();

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Reject order
     *
     * @param Order $order
     *
     * @return void
     *
     * @throws Exception
     */
    public function reject(Order $order): void
    {
        DB::beginTransaction();
        try {
            $this->lock($order, [OrderStatusEnum::APPROVAL_PENDING->value]);

            $order->update(['status' => OrderStatusEnum::REJECTED->value]);


           if ($order->orderable instanceof Project){
               $this->projectService->updateStatusWhenRejected($order->orderable);
           }

            RefundRequest::create([
                // not the client's fault: everything they paid, fees included
                'amount' => $order->paidAmount(),
                'refundable_id' => $order->getAttribute('id'),
                'refundable_type' => Order::class,
                'status' => RefundRequestStatusEnum::PENDING->value,
                'reason' => __('Order rejected'),
            ]);


            (new OrderNotificationService())->reject($order);

            DB::commit();

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Check if the user is the order seeker
     *
     * @param User $user
     * @param Order $order
     *
     * @return bool
     */
    public function isSeeker(User $user, Order $order): bool
    {
        if ((int) $order->getAttribute('seeker_id') === (int) $user->getAttribute('id')) {
            return true;
        }
        return false;
    }

    /**
     * Check if the order user is the provider
     *
     * @param User $user
     * @param Order $order
     *
     * @return bool
     */
    public function isProvider(User $user, Order $order): bool
    {
        if ((int) $order->getAttribute('provider_id') === (int) $user->getAttribute('id')) {
            return true;
        }

        return false;
    }

    /**
     * Request cancel order
     *
     * @param Order $order
     * @param array $data
     *
     * @return void
     *
     * @throws Exception
     */
    public function requestCancel(Order $order, array $data = []): void
    {
        DB::beginTransaction();
        try {
            $user = request()->user();
            $cancelledBy = null;
            if ($this->isSeeker($user, $order)) {
                $cancelledBy = 'seeker';
            } elseif ($this->isProvider($user, $order)) {
                $cancelledBy = 'provider';
            }


            $this->lock($order, [
                OrderStatusEnum::APPROVAL_PENDING->value,
                OrderStatusEnum::IN_PROGRESS->value,
                OrderStatusEnum::RELEASE_PENDING->value,
                OrderStatusEnum::REVISION->value,
            ]);

            $order->update([
                'status_before_cancel' => $order->getAttribute('status'),
                'cancel_requested_at' => now(),
                'status' => OrderStatusEnum::CANCEL_PENDING->value,
                'cancellation_reason' => $data['cancellation_reason'] ?? null,
                'cancelled_by' => $cancelledBy,
                'disputed_by' => $cancelledBy,
                'dispute_decision' => null,
                'dispute_resolved_at' => null,
            ]);

            RefundRequest::create([
                // asked by the freelancer: not the client's fault, everything they paid
                'amount' => $cancelledBy === 'provider' ? $order->paidAmount() : $order->getAttribute('price'),
                'refundable_id' => $order->getAttribute('id'),
                'refundable_type' => Order::class,
                'status' => RefundRequestStatusEnum::PENDING->value,
                'reason' => __('Order cancelled'),
            ]);

            if($order->orderable instanceof Project){
                $this->projectService->cancel($order->orderable, ['cancellation_reason' => $data['cancellation_reason'] ?? 'Order request Cancel'], false);
            }


            if ($cancelledBy === 'provider') {
                // the freelancer gives the work up: cancelled at once, the admin only sends the money back
                $order->update(['status' => OrderStatusEnum::CANCELLED->value, 'cancelled_at' => now()]);
                if ($order->orderable instanceof Project) {
                    $order->orderable->update(['status' => ProjectStatusEnum::CANCELLED->value]);
                    $order->orderable->selectedProposal?->update(['status' => ProposalStatusEnum::CANCELLED->value]);
                }
                (new OrderNotificationService())->cancelledByFreelancer($order, $data['cancellation_reason'] ?? null);
            } else {
                (new OrderNotificationService())->cancellationRequested($order, $user, $data['cancellation_reason'] ?? null);
            }

            DB::commit();

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * The requester takes back a cancel request the admin hasn't decided yet:
     * the order and its project go back to in progress, the pending refund request is removed.
     *
     * @throws Exception
     */
    public function withdrawCancel(Order $order, User $user): Order
    {
        if ($order->status !== OrderStatusEnum::CANCEL_PENDING->value) {
            throw new Exception(__('There is no cancellation request to withdraw'));
        }

        $role = $this->isSeeker($user, $order) ? 'seeker' : ($this->isProvider($user, $order) ? 'provider' : null);
        if ($role === null || ($order->cancelled_by && $order->cancelled_by !== $role)) {
            throw new Exception(__('Only the person who requested the cancellation can withdraw it'));
        }

        DB::beginTransaction();
        try {
            $this->lock($order, [OrderStatusEnum::CANCEL_PENDING->value]);
            $order->assertNotRefunded();
            $states = $order->statesBeforeCancel();

            $order->update([
                'status' => $states['order'],
                'status_before_cancel' => null,
                'cancel_requested_at' => null,
                'cancellation_reason' => null,
                'cancelled_by' => null,
                'disputed_by' => null,
            ]);

            RefundRequest::query()
                ->where('refundable_type', Order::class)
                ->where('refundable_id', $order->id)
                ->where('status', RefundRequestStatusEnum::PENDING->value)
                ->delete();

            if ($order->orderable instanceof Project) {
                $order->orderable->update([
                    'status' => $states['project'],
                    'cancellation_reason' => null,
                    'cancelled_at' => null,
                ]);
                $order->orderable->selectedProposal?->update(['status' => $states['proposal']]);
            }

            DB::commit();

            return $order->fresh();
        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Request dispute order
     *
     * @param Order $order
     * @param array $data
     *
     * @return void
     *
     * @throws Exception
     */
    public function requestDispute(Order $order, array $data = []): void
    {
        DB::beginTransaction();
        try {
            $user = request()->user();
            $disputedBy = null;
            if ($this->isSeeker($user, $order)) {
                $disputedBy = 'seeker';
            } elseif ($this->isProvider($user, $order)) {
                $disputedBy = 'provider';
            }


            $order->update([
                // declined by the admin = back to this status
                'status_before_cancel' => $order->getAttribute('status'),
                'status' => OrderStatusEnum::DISPUTED->value,
                'disputed_reason' => $data['disputed_reason'] ?? null,
                'disputed_by' => $disputedBy,
                'disputed_at' => now(),
                'dispute_decision' => null,
                'dispute_resolved_at' => null,
            ]);

            if ($order->orderable instanceof Project) {
                $order->orderable->update([
                    'status' => ProjectStatusEnum::DISPUTED->value
                ]);

                if ($order->orderable->selectedProposal) {
                    $order->orderable->selectedProposal->update([
                        'status' => ProposalStatusEnum::DISPUTED->value
                    ]);
                }
            }

            (new OrderNotificationService())->disputed($order, $user, $data['disputed_reason'] ?? null);

            DB::commit();

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Request cancel order
     *
     * @param Order $order
     * @param array $data
     *
     * @return void
     *
     * @throws Exception
     */
    public function requestRevision(Order $order, array $data): void
    {
        DB::beginTransaction();
        try {

            $order->update(['status' => OrderStatusEnum::REVISION->value]);
            $order->increment('revisions');

            OrderHistory::create([
                'order_id' => $order->getAttribute('id'),
                'initiator_id' => $order->seeker->id,
                'details' => $data['details'],
                'status' => OrderStatusEnum::REVISION->value,
            ]);

            (new OrderNotificationService())->revisionRequested($order, $data['details'] ?? null);

            DB::commit();

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Request cancel order
     *
     * @param Order $order
     * @param array $data
     *
     * @return void
     *
     * @throws Exception
     */
    public function requestRelease(Order $order, array $data): void
    {
        DB::beginTransaction();
        try {
            $orderHistory = OrderHistory::create([
                'order_id' => $order->getAttribute('id'),
                'initiator_id' => $order->getAttribute('provider_id'),
                'details' => $data['details'],
                'status' => OrderStatusEnum::RELEASE_PENDING->value,
            ]);

            if (isset($data['attachments'])) {
                StoreAttachmentAction::store($orderHistory, $data['attachments'], 'attachments', false);
            }


            $order->update(['status' => OrderStatusEnum::RELEASE_PENDING->value]);

            (new OrderNotificationService())->releaseRequested($order);

            DB::commit();

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Request cancel order
     *
     * @param Order $order
     * @param array $data
     *
     * @return void
     *
     * @throws Exception
     */
    public function rate(Order $order, array $data): void
    {
        DB::beginTransaction();
        try {
            $user = request()->user();

            // Check if user already rated this order
            $existingRate = Rate::where('order_id', $order->getAttribute('id'))
                ->where('user_id', $user->id)
                ->first();

            if ($existingRate) {
                DB::rollBack();
                throw new Exception(__('You have already rated this order'));
            }

            // Determine who is being rated
            $ratedUserId = $this->isSeeker($user, $order)
                ? $order->provider_id
                : $order->seeker_id;

            OrderHistory::create([
                'order_id' => $order->getAttribute('id'),
                'initiator_id' => $user->id,
                'details' => 'rated',
                'status' => $order->getAttribute('status'),
            ]);

            Rate::create([
                'user_id' => $user->id,
                'rated_user_id' => $ratedUserId,
                'order_id' => $order->getAttribute('id'),
                'comment' => $data['comment'] ?? null,
                'rate' => $data['rate'],
            ]);

            // Tell the rated party
            (new OrderNotificationService())->rated($order, $user);

            // Check if both parties have rated
            $totalRatings = Rate::where('order_id', $order->getAttribute('id'))->count();

            // If this is the first rating and status is RELEASED, change to COMPLETED
            if ($totalRatings === 1 && $order->getAttribute('status') === OrderStatusEnum::RELEASED->value) {
                $order->update(['status' => OrderStatusEnum::COMPLETED->value, 'completed_at' => now()]);

                if ($order->orderable instanceof Project) {
                    $this->projectService->complete($order->orderable);
                }

                (new OrderNotificationService())->complete($order);
            }

            DB::commit();

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Release the order
     *
     * @param Order $order
     *
     * @return void
     *
     * @throws Exception
     */
    public function release(Order $order): void
    {
        DB::beginTransaction();
        try {
            $this->lock($order, [OrderStatusEnum::REVISION->value, OrderStatusEnum::RELEASE_PENDING->value]);

            $commissionSetting = CommissionSetting::where([
                'key' => 'provider',
            ])->first();

            $provider_commissions = round($order->getAttribute('price') * $commissionSetting->value, 2);

            WalletService::createWallet($order->provider, 0, ($order->getAttribute('price') - $provider_commissions), __('Order released'), $order);

            Commission::create([
                'title' => 'Order provider commissions',
                'amount' => $provider_commissions,
                'payable_id' => $order->getAttribute('id'),
                'payable_type' => Order::class,
            ]);

            $order->update(['status' => OrderStatusEnum::RELEASED->value, 'released_at' => now(), 'provider_commissions' => $provider_commissions]);



            OrderHistory::create([
                'order_id' => $order->getAttribute('id'),
                'initiator_id' => $order->seeker->id,
                'details' => 'released',
                'status' => OrderStatusEnum::RELEASED->value,
            ]);
            (new OrderNotificationService())->release($order, (float) ($order->getAttribute('price') - $provider_commissions));

            DB::commit();

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Can this payment still create the project's order? Locks the project, so two payments
     * confirmed at the same moment can't both hire. Call inside a transaction.
     */
    public function canFulfilProject(PaymentGatewayCheckout $checkout, Project $project): bool
    {
        $project = Project::query()->whereKey($project->getKey())->lockForUpdate()->first();

        return $project
            && $project->status === ProjectStatusEnum::PENDING->value
            && !$this->projectService->isPaid($project);
    }

    /**
     * Lock the order and re-check its status, so a double tap (or two people at once) can't
     * run the same step twice. Call inside a transaction.
     *
     * @throws Exception
     */
    private function lock(Order $order, array $allowedStatuses): void
    {
        $status = Order::query()->whereKey($order->getKey())->lockForUpdate()->value('status');

        if (!in_array($status, $allowedStatuses, true)) {
            throw new Exception(__('This order was already updated, please refresh'));
        }

        $order->refresh();
    }
}
