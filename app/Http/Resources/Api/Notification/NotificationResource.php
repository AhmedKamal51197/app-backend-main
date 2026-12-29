<?php

namespace App\Http\Resources\Api\Notification;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defines a notification resource
 */
class NotificationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     *
     * @return array
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->uuid,
            'title' => $this->title,
            'body' => $this->body,
            'important' => $this->important,
            'seen' => $this->seen,
            'reference' => $this->reference,
            'reference_id' => $this->reference_id,
            'type' => $this->type,
            // client | freelancer | both: the side of the app this is about
            'role' => \App\Services\Notification\NotificationCatalog::EVENTS[$this->type]['role'] ?? 'both',
            'data' => (object) ($this->data ?? []),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
            'updated_at_iso' => $this->updated_at?->toIso8601String(),
        ];
    }
}
