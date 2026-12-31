<?php

namespace App\Services\Checkout;

use App\Enums\PaymentGatewaysEnum;
use App\Events\LogExceptionEvent;
use App\Models\PaymentGateway\PaymentGatewayCheckout;
use App\Models\ServicePackage;
use App\Models\User;
use App\Services\Payment\MyFatoorahService;
use App\Services\Payment\TapService;
use Exception;

/**
 * The service for checkout
 */
class CheckoutService
{
    /**
     * Load the checkout service
     *
     * @param MyFatoorahService $myFatoorahService
     * @param TapService $tapService
     */
    public function __construct(protected MyFatoorahService $myFatoorahService, protected TapService $tapService)
    {
    }

    /**
     * Store new checkout
     *
     * @param ServicePackage $package
     * @param User $user
     * @param array $data
     *
     * @return array
     *
     * @throws Exception
     */
    public function checkout(ServicePackage $package, User $user, array $data): array
    {
        // No transaction around the gateway: once Tap may have charged the card, our
        // checkout row must exist, whatever fails afterwards.
        try {

            $gateway = config('tap.enabled') ? PaymentGatewaysEnum::TAP : PaymentGatewaysEnum::MYFATOORAH;
            $extras = $data['extras'] ?? [];
            $price = ServiceExtras::price($package, $extras);

            $checkout = PaymentGatewayCheckout::create(($extras ? ['extras' => $extras] : []) + [
                'amount' => (new CheckoutPricingService())->total($price),
                // the order is created with this price, whatever happens to the original
                'base_price' => $price,
                'payable_id' => $package->getAttribute('id'),
                'payable_type' => ServicePackage::class,
                'user_id' => $user->getAttribute('id'),
                "payment_gateway" => $gateway->value,
            ]);

            $gatewayCheckout = $gateway === PaymentGatewaysEnum::TAP
                ? $this->tapService->checkout($user, $checkout)
                : $this->myFatoorahService->checkout(request()->user(), $checkout, $data['payment_method_id']);

            return $gatewayCheckout;

        } catch (Exception $exception) {
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }

    /**
     * Start a wallet top-up. The balance is only credited after the payment is
     * confirmed (see TapService::fulfil), never up front.
     *
     * @param User $user
     * @param array $data
     *
     * @return array
     *
     * @throws Exception
     */
    public function walletCheckout(User $user, array $data): array
    {
        // No transaction around the gateway: once Tap may have charged the card, our
        // checkout row must exist, whatever fails afterwards.
        try {
            $gateway = config('tap.enabled') ? PaymentGatewaysEnum::TAP : PaymentGatewaysEnum::MYFATOORAH;

            $checkout = PaymentGatewayCheckout::create([
                'amount' => $data['amount'],
                'payable_id' => $user->getAttribute('id'),
                'payable_type' => User::class,
                'user_id' => $user->getAttribute('id'),
                'payment_gateway' => $gateway->value,
            ]);

            $gatewayCheckout = $gateway === PaymentGatewaysEnum::TAP
                ? $this->tapService->checkout($user, $checkout)
                : $this->myFatoorahService->checkout($user, $checkout, $data['payment_method_id'] ?? null);

            return $gatewayCheckout;

        } catch (Exception $exception) {
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }
}
