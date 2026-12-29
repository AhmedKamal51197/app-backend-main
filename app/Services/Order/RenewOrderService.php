<?php

namespace App\Services\Order;

use App\Actions\Notification\NotificationAction;
use App\Enums\NotificationReferenceEnum;
use App\Enums\OrderStatusEnum;
use App\Enums\PaymentGatewaysEnum;
use App\Events\LogExceptionEvent;
use App\Models\CommissionSetting;
use App\Models\Order;
use App\Models\PaymentGateway\PaymentGatewayCheckout;
use App\Models\ServicePackage;
use App\Models\User;
use App\Services\Checkout\CheckoutPricingService;
use App\Services\Notifications\OrderNotificationService;
use App\Services\Payment\MyFatoorahService;
use App\Services\Payment\TapService;
use App\Services\Receipt\ReceiptService;
use App\Services\Wallet\WalletService;
use Exception;
use Illuminate\Support\Facades\DB;

/**
 * The service for renew the orders
 */
class RenewOrderService
{
    /**
     * Load the checkout service
     *
     * @param MyFatoorahService $myFatoorahService
     */
    public function __construct(protected MyFatoorahService $myFatoorahService)
    {
    }

    /**
     * Store new checkout for order
     *
     * @param Order $order
     * @param User $user
     *
     * @return array
     *
     * @throws Exception
     */
    public function checkout(Order $order, User $user, array $data): array
    {
        // No transaction around the gateway: once Tap may have charged the card, our
        // checkout row must exist, whatever fails afterwards.
        try {
            $package = $order->orderable;

            $gateway = config('tap.enabled') ? PaymentGatewaysEnum::TAP : PaymentGatewaysEnum::MYFATOORAH;

            $checkout = PaymentGatewayCheckout::create([
                'amount' => (new CheckoutPricingService())->total((float) $package->getAttribute('price')),
                // the order is created with this price, whatever happens to the original
                'base_price' => round((float) $package->getAttribute('price'), 2),
                'payable_id' => $order->getAttribute('id'),
                'payable_type' => Order::class,
                'user_id' => $user->getAttribute('id'),
                "payment_gateway" => $gateway->value,
            ]);

            // Resolved here because MyFatoorahService builds this service by hand with a single argument.
            $gatewayCheckout = $gateway === PaymentGatewaysEnum::TAP
                ? app(TapService::class)->checkout($user, $checkout)
                : $this->myFatoorahService->checkout(request()->user(), $checkout, $data['payment_method_id']);

            return $gatewayCheckout;

        } catch (Exception $exception) {
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Function to renew the order
     *
     * @param PaymentGatewayCheckout $checkout
     * @param Order $order
     * @param User $seeker
     *
     * @return Order
     *
     * @throws Exception
     */
    public function store(PaymentGatewayCheckout $checkout, Order $order, User $seeker): Order
    {
        DB::beginTransaction();
        try {

            $walletCredit = WalletService::createWallet($checkout->user, 0, $checkout->amount, __('Payment Transaction To Website Renew Order'), $checkout);
            ReceiptService::createReceipt($checkout->user, $checkout->amount, $walletCredit);

            $commissionSetting = CommissionSetting::where([
                'key' => 'seeker_renew',
            ])->first();

            $price = (float) ($checkout->base_price ?? $order->orderable->price);

            $newOrder = Order::create([
                'price' => $price,
                'paid_amount' => $checkout->amount,
                'seeker_commissions' => round($commissionSetting->value * $price, 2),
                'code' => '123456',
                'orderable_id' => $order->orderable->getAttribute('id'),
                'orderable_type' => ServicePackage::class,
                // a paid service starts at once, the freelancer doesn't have to accept it
                'status' => OrderStatusEnum::IN_PROGRESS->value,
                'approved_at' => now(),
                'seeker_id' => $seeker->getAttribute('id'),
                'allowed_revisions' => $order->orderable->getAttribute('revisions'),
                'provider_id' => $order->orderable->service->user_id,
                'parent_order_id' => $order->getAttribute('id'),
                'main_order' => false,
                'unlimited_revisions' => $order->orderable->unlimited_revisions
            ]);

            // Link the same chat from parent order to renewal order
            if ($order->chat) {
                $order->chat->update(['order_id' => $newOrder->id]);
            }

            WalletService::createWallet($checkout->user, $checkout->amount, 0, __('Renew Part time Order'), $checkout);




            (new OrderNotificationService())->renew($order);

            DB::commit();

            return $newOrder;

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }
}
