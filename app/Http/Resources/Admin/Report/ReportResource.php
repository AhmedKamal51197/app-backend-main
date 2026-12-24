<?php

namespace App\Http\Resources\Admin\Report;

use App\Http\Resources\Api\Response\ResponseResource;
use App\Http\Resources\Api\User\UserMiniResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defines report resource
 */
class ReportResource extends JsonResource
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
            'status' => $this->status->value,
            'user' => UserMiniResource::make($this->whenLoaded('user')),
            // What was reported: {type: project|service|portfolio|user, id, title}
            'reportable' => $this->reportable_type ? [
                'type' => strtolower(class_basename($this->reportable_type)),
                'id' => $this->reportable?->uuid,
                'title' => $this->reportable?->title ?? $this->reportable?->name,
            ] : null,
            // Who wrote the first message (the user, or an admin who opened the ticket).
            'created_by' => UserMiniResource::make($this->whenLoaded('creator')),
            'opened_by_admin' => $this->created_by !== null && $this->created_by !== $this->user_id,
            'responses_count' => $this->when(isset($this->responses_count), $this->responses_count),
            'latest_response' => ResponseResource::make($this->whenLoaded('latestResponse')),
            'responses' => ResponseResource::collection($this->whenLoaded('responses')),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
            'updated_at_iso' => $this->updated_at?->toIso8601String(),
        ];
    }
}
