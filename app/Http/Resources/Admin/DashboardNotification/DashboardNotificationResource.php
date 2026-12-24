<?php

namespace App\Http\Resources\Admin\DashboardNotification;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defines the dashboard notification resource
 */
class DashboardNotificationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->uuid,
            'title' => $this->title,
            'details' => $this->details,
            'type' => $this->type,
            // Open on click: type = project | service | order | refund_request | payment_request | report | skill | kyc
            'target' => $this->target_type ? ['type' => $this->target_type, 'id' => $this->target_id] : null,
            'resolved' => $this->resolved,
            'is_seen' => $this->is_seen,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
            'updated_at_iso' => $this->updated_at?->toIso8601String(),
        ];
    }
}
