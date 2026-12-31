<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A class defines the order model with relations
 */
class Order extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $casts = [
        'main_order' => 'boolean',
        'extras' => 'array',
        'approved_at' => 'datetime',
        'released_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'cancel_requested_at' => 'datetime',
        'completed_at' => 'datetime',
        'disputed_at' => 'datetime',
        'refunded_at' => 'datetime',
        'dispute_resolved_at' => 'datetime',
    ];
    /**
     * Guarded (id)
     *
     * @var string[]
     */
    protected $guarded = ['id'];

    /**
     * Define the ordarable
     *
     * @return MorphTo
     */
    public function orderable(): MorphTo
    {
        // what was bought stays readable after the freelancer deletes it
        return $this->morphTo()->withTrashed();
    }

    /**
     * Define the seeker relation
     *
     * @return BelongsTo
     */
    public function seeker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seeker_id');
    }

    /**
     * Define the provider relation
     *
     * @return BelongsTo
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_id');
    }

    /**
     * Adding booted function
     *
     * @return void
     */
    protected static function booted()
    {
        static::creating(function (Order $order) {
            // Set time from orderable if available
            if ($order->orderable && $order->orderable->days) {
                // the extras bought with a service add their days
                $order->time = $order->orderable->days + array_sum(array_column($order->extras ?? [], 'days'));
            }

            // Generate code like #ORD92-SK
            $order->code = self::generateCode();
        });
    }

    /**
     * Generate a custom code for the order
     *
     * @return string
     */
    protected static function generateCode(): string
    {
        $number = rand(10, 99);
        $suffix = strtoupper(substr(bin2hex(random_bytes(1)), 0, 6));

        return "#ORD{$number}-{$suffix}";
    }

    /**
     * Public function to define the relation with attachments
     *
     * @return MorphMany
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * Get the histories for the order.
     *
     * @return HasMany
     */
    public function histories(): HasMany
    {
        return $this->hasMany(OrderHistory::class);
    }

    /**
     * Define the relation with messages
     *
     * @return HasMany
     */
    public function messages(): HasMany
    {
        return $this->hasMany(OrderMessage::class);
    }

    /**
     * Define the orders has many renewals
     *
     * @return HasMany
     */
    public function renewals(): HasMany
    {
        return $this->hasMany(Order::class, 'parent_order_id');
    }

    /**
     * Define the original order
     *
     * @return BelongsTo
     */
    public function originalOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'parent_order_id');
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
     * Define the commissions relation
     *
     * @return MorphMany
     */
    public function commissions(): MorphMany
    {
        return $this->morphMany(Commission::class, 'payable');
    }

    /**
     * Define the rates relation (all ratings for this order)
     *
     * @return HasMany
     */
    public function rates(): HasMany
    {
        return $this->hasMany(Rate::class);
    }

    /**
     * Define the chat relation (single chat for this order)
     *
     * @return HasOne
     */
    public function chat(): HasOne
    {
        return $this->hasOne(Chat::class);
    }

    /**
     * Where the order, its project and the hired proposal go back to when a cancel
     * request is withdrawn or rejected.
     *
     * @return array{order: string, project: string, proposal: string}
     */
    public function statesBeforeCancel(): array
    {
        $order = $this->getAttribute('status_before_cancel') ?: \App\Enums\OrderStatusEnum::IN_PROGRESS->value;
        $waiting = $order === \App\Enums\OrderStatusEnum::APPROVAL_PENDING->value;

        return [
            'order' => $order,
            'project' => $waiting ? \App\Enums\ProjectStatusEnum::PENDING->value : \App\Enums\ProjectStatusEnum::IN_PROGRESS->value,
            'proposal' => $waiting ? \App\Enums\ProposalStatusEnum::ACCEPTED->value : \App\Enums\ProposalStatusEnum::IN_PROGRESS->value,
        ];
    }

    /**
     * The user's orders. An account that is both client and freelancer sees the side it is using now.
     */
    public function scopeForUser($query, User $user)
    {
        $side = $user->hasBothRoles() ? $user->activeRole() : null;

        return $query->where(fn ($query) => $query
            ->when($side !== 'seeker', fn ($q) => $q->orWhere('provider_id', $user->id))
            ->when($side !== 'provider', fn ($q) => $q->orWhere('seeker_id', $user->id)));
    }

    /** The price of the service without its extras. */
    public function packagePrice(): float
    {
        return round((float) $this->price - array_sum(array_column($this->extras ?? [], 'price')), 2);
    }

    /**
     * Everything the client paid for this order (price + commission + gateway fee).
     */
    public function paidAmount(): float
    {
        if ($this->paid_amount !== null) {
            return (float) $this->paid_amount;
        }

        // Older orders: the payment they were created from.
        $paid = \App\Models\PaymentGateway\PaymentGatewayCheckout::query()
            ->where('payable_type', $this->parent_order_id ? self::class : $this->orderable_type)
            ->where('payable_id', $this->parent_order_id ?: $this->orderable_id)
            ->where('user_id', $this->seeker_id)
            ->where('is_processed', true)
            ->where('created_at', '<=', $this->created_at)
            ->where(fn ($query) => $query->whereNull('gateway_status')
                ->orWhere('gateway_status', '!=', \App\Services\Payment\TapService::CHARGE_REFUND_NEEDED))
            ->latest('id')
            ->value('amount');

        return max((float) $paid, (float) $this->price);
    }

    /**
     * Once the refund is approved the order can't come back to life (it would pay both sides).
     *
     * @throws \Exception
     */
    public function assertNotRefunded(): void
    {
        $refunded = RefundRequest::query()
            ->where('refundable_type', self::class)
            ->where('refundable_id', $this->getKey())
            ->where('status', \App\Enums\RefundRequestStatusEnum::APPROVED->value)
            ->exists();

        if ($refunded) {
            throw new \Exception(__('The refund of this order was already approved'));
        }
    }

    /**
     * The dispute or cancel request the admin has to decide, for the dashboard (null = none).
     */
    public function disputeInfo(): ?array
    {
        $open = in_array($this->status, [\App\Enums\OrderStatusEnum::DISPUTED->value, \App\Enums\OrderStatusEnum::CANCEL_PENDING->value], true);
        if (!$open && !$this->dispute_decision) {
            return null;
        }

        return [
            'state' => $open ? 'open' : 'resolved',
            // client_favored | rejected
            'decision' => $open ? null : $this->dispute_decision,
            'resolved_at_iso' => $open ? null : $this->dispute_resolved_at?->toIso8601String(),
        ];
    }

    /**
     * The cancel request on this order, for the app (null = none).
     *
     * @return array<string, mixed>|null
     */
    public function cancellationInfo(?User $viewer): ?array
    {
        $state = match ($this->status) {
            \App\Enums\OrderStatusEnum::CANCEL_PENDING->value => 'pending',
            \App\Enums\OrderStatusEnum::CANCELLED->value => 'approved',
            default => null,
        };
        if ($state === null) {
            return null;
        }

        $byProvider = $this->cancelled_by === 'provider';
        $requester = $byProvider ? $this->provider : $this->seeker;

        return [
            'state' => $state,
            'requested_by' => $byProvider ? 'freelancer' : 'client',
            'requester' => $requester ? ['id' => $requester->uuid, 'name' => $requester->name] : null,
            'reason' => $this->cancellation_reason,
            'requested_at_iso' => $this->cancel_requested_at?->toIso8601String(),
            // the requester can withdraw while the admin hasn't decided
            'can_withdraw' => $state === 'pending' && $viewer && $requester && (int) $viewer->id === (int) $requester->id,
        ];
    }
}
