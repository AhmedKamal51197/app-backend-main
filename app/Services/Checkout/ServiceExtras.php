<?php

namespace App\Services\Checkout;

use App\Enums\ServiceTypeEnum;
use App\Models\ServicePackage;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The extras a client buys together with a service, in one payment. The first package of a
 * service is the service itself, its other packages are the extras.
 */
class ServiceExtras
{
    /**
     * @param string[] $ids
     *
     * @return array<int, array{id: string, title: ?string, price: float, days: int}>
     *
     * @throws HttpResponseException a 422, shaped like the other validation errors
     */
    public static function resolve(ServicePackage $package, array $ids): array
    {
        if (! $ids) {
            return [];
        }

        $packages = ServicePackage::query()->where('service_id', $package->service_id)->orderBy('id')->get();
        $extras = $packages->skip(1)->whereIn('uuid', $ids);

        if ($package->service?->type !== ServiceTypeEnum::ONE_TIME->value
            || $packages->first()?->id !== $package->id
            || $extras->count() !== count($ids)) {
            $message = __('The selected extras are not available for this service');

            throw new HttpResponseException(response()->json([
                'error' => true, 'message' => $message, 'errors' => ['extra_ids' => [$message]],
            ], 422));
        }

        return $extras->map(fn (ServicePackage $extra) => [
            'id' => $extra->uuid,
            'title' => $extra->getAttribute('title'),
            'price' => round((float) $extra->price, 2),
            'days' => (int) $extra->days,
        ])->values()->all();
    }

    /** The price of the service with its extras. */
    public static function price(ServicePackage $package, array $extras): float
    {
        return round((float) $package->price + array_sum(array_column($extras, 'price')), 2);
    }
}
