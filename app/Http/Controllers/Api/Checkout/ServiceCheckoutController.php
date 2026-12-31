<?php

namespace App\Http\Controllers\Api\Checkout;

use App\Events\LogExceptionEvent;
use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\Api\Checkout\ServiceCheckoutRequest;
use App\Models\ServicePackage;
use App\Services\Checkout\CheckoutPricingService;
use App\Services\Checkout\CheckoutService;
use App\Services\Checkout\ServiceExtras;
use Exception;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;

/**
 * A class defines the Service Package checkout controller
 */
class ServiceCheckoutController extends BaseApiController
{
    /**
     * Call the service
     *
     * @param CheckoutService $service
     */
    public function __construct(protected CheckoutService $service)
    {

    }

    /**
     * Store a new checkout
     *
     * @param ServiceCheckoutRequest $request
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function checkout(ServiceCheckoutRequest $request): JsonResponse
    {
        try {
            $data = $request->validated();

            $package = ServicePackage::where('uuid', $data['package_id'])->firstOrFail();

            if ($error = $this->purchaseError($package)) {
                return $this->jsonError($error);
            }

            $data['extras'] = ServiceExtras::resolve($package, $data['extra_ids'] ?? []);

            $checkout = $this->service->checkout($package, request()->user(), $data);

            return $this->jsonSuccess(($checkout), __('Checkout Added successfully'));

        } catch (HttpResponseException $exception) {
            throw $exception;
        } catch (Exception $exception) {
            event(new LogExceptionEvent($exception));

            return $this->jsonError(__('Error while creating checkout, please try again later'));
        }
    }

    /**
     * Invoice breakdown (service price + platform commission + gateway fee)
     * to show the buyer before starting payment.
     *
     * @param ServiceCheckoutRequest $request
     *
     * @return JsonResponse
     */
    public function preview(ServiceCheckoutRequest $request): JsonResponse
    {
        $data = $request->validated();
        $package = ServicePackage::where('uuid', $data['package_id'])->firstOrFail();

        if ($error = $this->purchaseError($package)) {
            return $this->jsonError($error);
        }

        $extras = ServiceExtras::resolve($package, $data['extra_ids'] ?? []);

        // service_price is the service with its extras
        return $this->jsonSuccess((new CheckoutPricingService())->breakdown(ServiceExtras::price($package, $extras)) + [
            'package_price' => round((float) $package->getAttribute('price'), 2),
            'extras' => $extras,
            'days' => (int) $package->getAttribute('days') + array_sum(array_column($extras, 'days')),
        ]);
    }

    /**
     * Reason the current user can't buy this package, or null when allowed.
     *
     * @param ServicePackage $package
     *
     * @return string|null
     */
    private function purchaseError(ServicePackage $package): ?string
    {
        $service = $package->service;

        if (!$service || !$service->isPurchasable()) {
            return __('This service is not available');
        }

        if ((int) $service->user_id === (int) request()->user()->id) {
            return __('You cannot purchase your own service');
        }

        return null;
    }
}


