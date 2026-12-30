<?php

namespace App\Http\Resources\Api\Project;

use App\Http\Resources\Api\Attachment\AttachmentResource;
use App\Http\Resources\Api\Category\CategoryResource;
use App\Http\Resources\Api\Proposal\ProposalResource;
use App\Http\Resources\Api\Rate\RateResource;
use App\Http\Resources\Api\SubCategory\SubCategoryResource;
use App\Http\Resources\Api\User\UserMiniResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class defines the project resource
 */
class ProjectResource extends JsonResource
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
            'title' => $this->title,
            'description' => $this->description,
            'status' => $this->status,
            // unpaid | paid | refunded
            'payment_status' => $this->resource->paymentStatus(),
            'is_approved' => $this->is_approved,
            // under_review | approved | rejected (rejected = an admin rejected it, see rejection_reason)
            'review_status' => $this->is_approved ? 'approved' : ($this->rejected_at ? 'rejected' : 'under_review'),
            'rejection_reason' => $this->is_approved ? null : $this->rejection_reason,
            'rejected_at_iso' => $this->is_approved ? null : $this->rejected_at?->toIso8601String(),
            'min_price' => $this->min_price,
            'max_price' => $this->max_price,
            'time' => $this->time,
            'cancellation_reason' => $this->cancellation_reason,
            // who asked to cancel, and whether the admin decided yet (null = no request)
            'cancellation' => $this->cancellationInfo($request->user()),
            // the paid order, for its two parties: deliver, release, revision, cancel, dispute, rate
            'order_id' => $this->orderIdFor($request->user()),
            'cancelled_at' => $this->cancelled_at,
            'completed_at' => $this->completed_at,
            'started_at' => $this->started_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'sub_category' => SubCategoryResource::make($this->whenLoaded('subCategory')),
            'user' => UserMiniResource::make($this->whenLoaded('user')),
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
            // the hired freelancer: null until the client pays (a choice before paying is not a hire)
            'selected_proposal' => $this->whenLoaded('selectedProposal', fn () => $this->isHired()
                ? ProposalResource::make($this->selectedProposal)
                : null),
            'proposals' => ProposalResource::collection($this->whenLoaded('proposals')),
            'proposals_count' => $this->proposals_count ?? $this->whenLoaded('proposals', fn() => $this->proposals->count()),
            'rates' => RateResource::collection($this->whenLoaded('rates')),
        ];
    }
}
