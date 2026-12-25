<?php

namespace App\Http\Controllers\Api\Checkout;

use App\Http\Controllers\Api\BaseApiController;
use App\Services\Payment\MyFatoorahService;
use Exception;
use Illuminate\Http\JsonResponse;

/**
 * A class defines myfatoorah payment method controller
 */
class MyFatoorahPaymentMethodsController extends BaseApiController
{
    /**
     * Call the service
     *
     * @param MyFatoorahService $service
     */
    public function __construct(protected MyFatoorahService $service)
    {

    }

    /**
     * Store a new checkout
     *
     * @return JsonResponse
     *
     * @throws Exception
     */
    public function checkout(): JsonResponse
    {
        // Tap shows the methods on its own page: app versions that still ask for the list get
        // one entry, so paying never depends on MyFatoorah being up.
        if (config('tap.enabled')) {
            return $this->jsonSuccess([
                'status' => true,
                'paymentMethods' => [[
                    'PaymentMethodId' => 1,
                    'PaymentMethodAr' => 'بطاقة',
                    'PaymentMethodEn' => 'Card',
                    'PaymentMethodCode' => 'tap',
                    'IsDirectPayment' => false,
                    'ServiceCharge' => 0,
                    'TotalAmount' => 0,
                    'CurrencyIso' => config('tap.currency', 'SAR'),
                    'ImageUrl' => '',
                ]],
            ]);
        }

        return $this->jsonSuccess($this->service->getPaymentMethods());
    }
}


