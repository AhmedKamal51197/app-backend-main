<?php

namespace App\Http\Resources\Api\Package;

use App\Http\Resources\Admin\Order\OrderResource;
use App\Http\Resources\Api\Service\ServiceResource;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defined package resource
 */
class PackageResource extends JsonResource
{
    private ?bool $isExtra = null;

    /** The packages of one service: the first one is the service, the others are its extras. */
    public static function ofService(iterable $packages): array
    {
        $packages = collect($packages)->sortBy('id')->values();

        return $packages->map(function ($package, int $index) {
            $resource = new static($package);
            $resource->isExtra = $index > 0;

            return $resource;
        })->all();
    }

    /**
     * Transform the resource into an array.
     *
     * @param $request
     *
     * @return array
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->uuid,
            'title' => $this->title,
            'price' => $this->price,
            // false = the service itself, true = an extra that can be added to it
            'is_extra' => $this->when($this->isExtra !== null, $this->isExtra),
            'days' => $this->days,
            'revisions' => $this->revisions,
            'unlimited_revisions' => $this->unlimited_revisions,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
            'updated_at_iso' => $this->updated_at?->toIso8601String(),
            'features' => PackageFeatureResource::collection($this->whenLoaded('features')),
            'service' => ServiceResource::make($this->whenLoaded('service')),
            'orders' => OrderResource::collection($this->whenLoaded('orders')),
        ];
    }
}
