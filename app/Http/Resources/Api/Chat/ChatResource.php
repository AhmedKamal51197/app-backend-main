<?php

namespace App\Http\Resources\Api\Chat;

use App\Http\Resources\Api\Message\MessageResource;
use App\Http\Resources\Api\User\UserMiniResource;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defined chat resource
 */
class ChatResource extends JsonResource
{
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
            'type' => $this->type->value,
            'is_active' => $this->is_active,
            'participants' => UserMiniResource::collection($this->whenLoaded('participants')),
            'messages' => MessageResource::collection($this->whenLoaded('messages')),
            // Newest message with its sender (chat list).
            'last_message' => MessageResource::make($this->whenLoaded('lastMessage')),
            // What the chat is about: project / service / job (null for a direct chat).
            'subject' => $this->when($this->relationLoaded('chattable'), fn () => $this->chattable && !$this->chattable instanceof \App\Models\User ? [
                'type' => $this->type->value,
                'id' => $this->chattable->uuid ?? null,
                'title' => $this->chattable->title ?? null,
            ] : null),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
            'updated_at_iso' => $this->updated_at?->toIso8601String(),
        ];
    }
}
