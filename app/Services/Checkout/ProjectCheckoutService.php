<?php

namespace App\Services\Checkout;

use App\Enums\PaymentGatewaysEnum;
use App\Events\LogExceptionEvent;
use App\Models\PaymentGateway\PaymentGatewayCheckout;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Payment\MyFatoorahService;
use App\Services\Payment\TapService;
use Exception;

/**
 * The service for proposal checkout
 */
class ProjectCheckoutService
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
     * Store new proposal checkout
     *
     * @param Proposal $proposal
     * @param User $user
     * @param array $data
     *
     * @return array
     *
     * @throws Exception
     */
    public function checkout(Project $project, User $user, array $data, ?Proposal $proposal = null): array
    {
        // No transaction around the gateway: once Tap may have charged the card, our
        // checkout row must exist, whatever fails afterwards.
        try {
            $proposal = $proposal ?? $project->selectedProposal;

            $gateway = config('tap.enabled') ? PaymentGatewaysEnum::TAP : PaymentGatewaysEnum::MYFATOORAH;

            $checkout = PaymentGatewayCheckout::create([
                'amount' => (new CheckoutPricingService())->total((float) $proposal->price),
                // the order is created with this price, whatever happens to the original
                'base_price' => round((float) $proposal->price, 2),
                'payable_id' => $project->id,
                'payable_type' => Project::class,
                // the freelancer hired when this payment succeeds
                'proposal_id' => $proposal->id,
                'user_id' => $user->id,
                'payment_gateway' => $gateway->value,
            ]);

            $gatewayCheckout = $gateway === PaymentGatewaysEnum::TAP
                ? $this->tapService->checkout($user, $checkout)
                : $this->myFatoorahService->checkout($user, $checkout, $data['payment_method_id']);

            return $gatewayCheckout;

        } catch (Exception $exception) {
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }
}
