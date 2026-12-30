<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Project extends Model
{
    use HasUuid;
    use HasFactory;
    use SoftDeletes;

    /**
     * The attributes that aren't mass assignable.
     *
     * @var array<string>|bool
     */
    protected $guarded = ['id'];


    protected $casts = [
        'min_price' => 'decimal:2',
        'max_price' => 'decimal:2',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'cancelled_at' => 'datetime',
        'completed_at' => 'datetime',
        'started_at' => 'datetime',
        'is_approved' => 'boolean',
        'rejected_at' => 'datetime',
    ];

    /**
     * Define the relation with the user
     *
     * @return BelongsTo
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Define the attachments relation
     *
     * @return MorphMany
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * Define the proposals relation
     *
     * @return HasMany
     */
    public function proposals(): HasMany
    {
        return $this->hasMany(Proposal::class);
    }

    /**
     * Define the selected proposal relation
     *
     * @return BelongsTo
     */
    public function selectedProposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class, 'selected_proposal_id');
    }

    /**
     * Define the category relation
     *
     * @return BelongsTo
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Define the sub category relation
     *
     * @return BelongsTo
     */
    public function subCategory(): BelongsTo
    {
        return $this->belongsTo(SubCategory::class);
    }

    /**
     * Define the orders relation (polymorphic)
     *
     * @return MorphMany
     */
    public function orders(): MorphMany
    {
        return $this->morphMany(Order::class, 'orderable');
    }

    /**
     * The cancellation request on this project, for the app and the dashboard
     * (null when nobody asked to cancel it).
     *
     * state: pending (waiting for the admin) | approved (cancelled)
     * requested_by: client | freelancer (an unpaid project can only be cancelled by its owner)
     */
    public function cancellationInfo(?User $viewer = null): ?array
    {
        $state = match ($this->status) {
            \App\Enums\ProjectStatusEnum::CANCEL_PENDING->value => 'pending',
            \App\Enums\ProjectStatusEnum::CANCELLED->value => 'approved',
            default => null,
        };
        if ($state === null) {
            return null;
        }

        $order = $this->orders()->latest('id')->first();
        $role = $order?->cancelled_by === 'provider' ? 'freelancer' : 'client';
        $requester = $role === 'freelancer' ? $order?->provider : ($order?->seeker ?? $this->user);

        return [
            'state' => $state,
            'requested_by' => $role,
            'requester' => $requester ? [
                'id' => $requester->uuid,
                'name' => $requester->name,
            ] : null,
            'reason' => $this->cancellation_reason,
            'requested_at_iso' => $this->cancelled_at?->toIso8601String(),
            'order_id' => $order?->uuid,
            // the requester can withdraw the request while the admin hasn't decided
            'can_withdraw' => $state === 'pending' && $viewer && $requester && (int) $viewer->id === (int) $requester->id,
        ];
    }

    /**
     * Get the project rates (all ratings for this project)
     *
     * @return HasManyThrough
     */
    public function rates(): HasManyThrough
    {
        return $this->hasManyThrough(
            Rate::class,
            Order::class,
            'orderable_id',
            'order_id',
            'id',
            'id'
        )->where('orders.orderable_type', self::class);
    }

    /**
     * Define the chat relation (polymorphic)
     *
     * @return MorphMany
     */
    public function chats(): MorphMany
    {
        return $this->morphMany(Chat::class, 'chattable');
    }

    /**
     * Is a freelancer hired? Yes once the client paid, even before the freelancer starts.
     */
    public function isHired(): bool
    {
        return $this->selected_proposal_id
            && ($this->status !== \App\Enums\ProjectStatusEnum::PENDING->value || $this->orders()->exists());
    }

    /**
     * unpaid | paid | refunded: did the client pay the hired freelancer's price?
     */
    public function paymentStatus(): string
    {
        // nobody chosen yet = nothing paid (most projects in lists: no query)
        if (!$this->selected_proposal_id) {
            return 'unpaid';
        }

        $status = $this->orders()->latest('id')->value('status');

        return match ($status) {
            null => 'unpaid',
            \App\Enums\OrderStatusEnum::REFUNDED->value => 'refunded',
            default => 'paid',
        };
    }

    /**
     * The uuid of the project's order when the viewer is its client or freelancer.
     */
    public function orderIdFor(?User $viewer): ?string
    {
        // nobody chosen yet = nothing paid (most projects in lists: no query)
        if (!$viewer || !$this->selected_proposal_id) {
            return null;
        }

        return $this->orders()
            ->where(fn ($query) => $query->where('seeker_id', $viewer->id)->orWhere('provider_id', $viewer->id))
            ->latest('id')
            ->value('uuid');
    }
}
