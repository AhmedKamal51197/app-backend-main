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
            // What the chat is about (null = a direct chat): title, picture and state for the chat banner.
            'subject' => $this->subject(),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
            'updated_at_iso' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * status for a service: open (only talking) | active (the client bought it, order not finished)
     *                       | completed | cancelled;  for a project: the project status.
     */
    private function subject(): ?array
    {
        $subject = $this->chattable;
        if (!$subject || $subject instanceof \App\Models\User) {
            return null;
        }

        $status = $subject->status ?? null;
        $orderId = null;
        if ($subject instanceof \App\Models\Service) {
            $order = \App\Models\Order::query()
                ->where('orderable_type', \App\Models\ServicePackage::class)
                ->whereIn('orderable_id', $subject->packages()->select('id'))
                ->whereIn('seeker_id', $this->participants->pluck('id'))
                ->latest('id')
                ->first();
            $orderId = $order?->uuid;
            $status = match (true) {
                !$order => 'open',
                in_array($order->status, ['completed', 'released'], true) => 'completed',
                in_array($order->status, ['cancelled', 'refunded', 'rejected'], true) => 'cancelled',
                default => 'active',
            };
        }

        $image = $subject->attachments()->first();

        return [
            'type' => $this->type->value,
            'id' => $subject->uuid ?? null,
            'title' => $subject->title ?? null,
            'image' => $image ? (\App\Http\Resources\Api\Attachment\AttachmentResource::make($image)->resolve()['url'] ?? null) : null,
            'status' => $status instanceof \BackedEnum ? $status->value : $status,
            'order_id' => $orderId,
        ];
    }
}
