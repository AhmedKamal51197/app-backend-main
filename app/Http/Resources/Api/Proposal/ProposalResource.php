<?php

namespace App\Http\Resources\Api\Proposal;

use App\Http\Resources\Api\Attachment\AttachmentResource;
use App\Http\Resources\Api\Project\ProjectResource;
use App\Http\Resources\Api\User\UserMiniResource;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defines the project resource
 */
class ProposalResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->uuid,
            // The project this proposal belongs to: use it (not `id`) to open the project details.
            'project_id' => $this->relationLoaded('project')
                ? $this->project?->uuid
                : \App\Models\Project::query()->whereKey($this->project_id)->value('uuid'),
            'description' => $this->description,
            'status' => $this->status,
            'price' => $this->price,
            'time' => $this->time,
            'is_selected' => $this->is_selected,
            // pending | active | completed | excluded | cancelled (see ProposalService::whereHireStatus)
            'hire_status' => $this->hireStatus(),
            // when the offer was sent
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at,
            'user' => UserMiniResource::make($this->whenLoaded('user')),
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
            'project' => ProjectResource::make($this->whenLoaded('project')),
        ];
    }

    private function hireStatus(): string
    {
        $status = $this->status instanceof \BackedEnum ? $this->status->value : (string) $this->status;

        return match ($status) {
            'accepted', 'in_progress', 'disputed', 'cancel_pending' => 'active',
            'completed' => 'completed',
            'rejected' => 'excluded',
            'cancelled', 'refunded' => 'cancelled',
            default => ($this->relationLoaded('project') && $this->project && $this->project->status !== 'pending')
                ? 'cancelled'
                : 'pending',
        };
    }
}
