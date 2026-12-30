<?php

namespace App\Models;

use App\Traits\HasUuid;
use App\Traits\HidesContent;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A class defines the Service model with relations
 */
class Service extends Model
{
    use HasUuid;
    use HidesContent;
    use HasFactory;
    use SoftDeletes;

    /**
     * Guarded (id)
     *
     * @var string[]
     */
    protected $guarded = ['id'];

    /**
     * Adding sub category with
     *
     * @var string[]
     */
    protected $with = ['subCategory'];

    /**
     * Variables should be casts
     *
     * @var string[]
     */
    protected $casts = [
        'created_at' => 'date',
        'updated_at' => 'date',
        'hidden' => 'boolean',
        'custom_offer' => 'boolean',
        'is_approved' => 'boolean',
        'rejected_at' => 'datetime',
        'first_approved_at' => 'datetime',
    ];

    /** The services of a banned freelancer are not shown to clients. */
    public function scopeOwnerNotBanned($query)
    {
        return $query->whereDoesntHave('user', fn ($user) => $user->banned());
    }

    /** Orders whose money went back to the client are not sales. */
    public const NOT_SOLD_STATUSES = ['cancelled', 'refunded', 'rejected'];

    /** The sales of this service, packages deleted later included. */
    public function sales(): Builder
    {
        return Order::query()
            ->where('orderable_type', ServicePackage::class)
            ->whereIn('orderable_id', ServicePackage::withTrashed()->where('service_id', $this->id)->select('id'))
            ->whereNotIn('status', self::NOT_SOLD_STATUSES);
    }

    /** Adds purchase_count and total_revenue to a list, counted the same way as sales(). */
    public function scopeWithSales(Builder $query): Builder
    {
        $sales = fn (string $value) => Order::query()
            ->join('service_packages', 'service_packages.id', '=', 'orders.orderable_id')
            ->where('orders.orderable_type', ServicePackage::class)
            ->whereNotIn('orders.status', self::NOT_SOLD_STATUSES)
            ->whereColumn('service_packages.service_id', 'services.id')
            ->selectRaw($value);

        return $query->addSelect([
            'purchase_count' => $sales('COUNT(*)'),
            'total_revenue' => $sales('COALESCE(SUM(orders.price), 0)'),
        ]);
    }

    /** Bought, and the work is not finished yet: it can't be changed. */
    public function hasActiveOrders(): bool
    {
        return Order::query()
            ->where('orderable_type', ServicePackage::class)
            ->whereIn('orderable_id', ServicePackage::withTrashed()->where('service_id', $this->id)->select('id'))
            ->whereIn('status', User::HELD_ORDER_STATUSES)
            ->exists();
    }

    /** Can a client buy it now? Custom offers are private (hidden) and need no review. */
    public function isPurchasable(): bool
    {
        return !$this->trashed()
            && !$this->user?->isBanned()
            && ($this->custom_offer || ($this->is_approved && !$this->getAttribute('hidden')));
    }

    /** Changed by its owner: the admin reviews it again, clients don't see it meanwhile. */
    public function sendToReview(): void
    {
        if (!$this->custom_offer) {
            $this->update(['is_approved' => false, 'rejected_at' => null, 'rejection_reason' => null]);
        }
    }

    /**
     * Define the user relation
     *
     * @return BelongsTo
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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
     * Relation with attachments
     *
     * @return MorphMany
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * Define the relation with skills table
     *
     * @return HasMany
     */
    public function skills(): HasMany
    {
        return $this->hasMany(ServiceTag::class);
    }

    /**
     * Define the relation with service packages table
     *
     * @return HasMany
     */
    public function packages(): HasMany
    {
        return $this->hasMany(ServicePackage::class);
    }

    /**
     * Return the description thats with the user service
     *
     * @return string
     */
    public function description(): string
    {
        return $this->description_ar;
    }

    /**
     * Define the favorites relations
     *
     * @return HasMany
     */
    public function favorites(): HasMany
    {
        return $this->hasMany(FavoriteService::class);
    }

    /**
     * Define if the service is favorite
     *
     * @return bool
     */
    public function isFavorite(): bool
    {
        $user = request()->user();

        if (!$user) {
            return false;
        }

        return $this->favorites()
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * Define the average rate
     *
     * @return float
     */
    public function averageRate(): float
    {
        if ($this->getAttribute('rates_avg_value') !== null || array_key_exists('rates_avg_value', $this->attributes)) {
            return round((float) $this->getAttribute('rates_avg_value'), 2);
        }

        return round($this->ratesQuery()->avg('rate') ?? 0, 2);
    }

    /**
     * Define the ratings count
     *
     * @return int
     */
    public function ratingsCount(): int
    {
        if (array_key_exists('rates_count_value', $this->attributes)) {
            return (int) $this->getAttribute('rates_count_value');
        }

        return $this->ratesQuery()->count();
    }

    /**
     * Ratings of this service: rates on orders of any of its packages.
     * (Orders point to a package, not to the service, so rates() below — matching
     * the order to the service id — counted ratings of unrelated services.)
     */
    public function ratesQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return Rate::query()->whereHas('order', fn ($query) => $query
            ->where('orderable_type', ServicePackage::class)
            ->whereIn('orderable_id', ServicePackage::query()->select('id')->where('service_id', $this->getKey())));
    }

    /**
     * Adds rates_avg_value / rates_count_value to a services query (one query for a whole list).
     */
    public function scopeWithRating(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        $base = fn () => Rate::query()
            ->join('orders', 'orders.id', '=', 'rates.order_id')
            ->join('service_packages', 'service_packages.id', '=', 'orders.orderable_id')
            ->where('orders.orderable_type', ServicePackage::class)
            ->whereNull('rates.deleted_at')
            ->whereColumn('service_packages.service_id', 'services.id');

        return $query
            ->selectSub($base()->selectRaw('avg(rates.rate)'), 'rates_avg_value')
            ->selectSub($base()->selectRaw('count(*)'), 'rates_count_value');
    }

    /**
     * Get the rates through orders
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
        )->where('orders.orderable_type', ServicePackage::class);
    }

    /**
     * Get all orders for this service through packages
     *
     * @return HasManyThrough
     */
    public function orders(): HasManyThrough
    {
        return $this->hasManyThrough(
            Order::class,
            ServicePackage::class,
            'service_id',
            'orderable_id',
            'id',
            'id'
        )->withTrashedParents()->where('orders.orderable_type', ServicePackage::class);
    }

    /**
     * Define the chats relation (polymorphic)
     *
     * @return MorphMany
     */
    public function chats(): MorphMany
    {
        return $this->morphMany(Chat::class, 'chattable');
    }
}
