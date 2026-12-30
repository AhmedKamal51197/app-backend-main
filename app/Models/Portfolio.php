<?php

namespace App\Models;

use App\Traits\HasUuid;
use App\Traits\HidesContent;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A class defined for the portfolio
 */
class Portfolio extends Model
{
    use HasFactory;
    use HasUuid;
    use HidesContent;
    use SoftDeletes;

    /** The cover image + an album of up to 5 files. */
    public const MAX_ATTACHMENTS = 6;

    protected $guarded = ['id'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'hidden' => 'boolean',
        'is_approved' => 'boolean',
        'first_approved_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    /** Works everyone can see. */
    public function scopeVisible($query)
    {
        return $query->where('hidden', false)->where('is_approved', true);
    }

    /** Changed by its owner: reviewed again (when works are reviewed, or after a rejection). */
    public function sendToReview(): void
    {
        if (config('moawen.review_portfolios') || $this->rejected_at) {
            $this->update(['is_approved' => false, 'rejected_at' => null, 'rejection_reason' => null]);
        }
    }

    /**
     * Get the user associated with the portfolio.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Define the relation with attachments
     *
     * @return MorphMany
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * Define the relation with skills
     *
     * @return HasMany
     */
    public function skills(): HasMany
    {
        return $this->hasMany(PortfolioSkill::class);
    }

    /**
     * Define the relation with category
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Define the relation with sub-category
     */
    public function subCategory(): BelongsTo
    {
        return $this->belongsTo(SubCategory::class);
    }

    /**
     * Define the favorites relations
     */
    public function favorites(): HasMany
    {
        return $this->hasMany(FavoritePortfolio::class);
    }

    /**
     * Define if the portfolio is favorite
     */
    public function isFavorite(): bool
    {
        $user = request()->user();

        if (! $user) {
            return false;
        }

        return $this->favorites()
            ->where('user_id', $user->id)
            ->exists();
    }
}
