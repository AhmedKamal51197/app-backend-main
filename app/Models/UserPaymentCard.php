<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A card saved at Tap for a user. Only Tap ids and display data are stored here.
 */
class UserPaymentCard extends Model
{
    use HasUuid;

    protected $guarded = ['id'];

    protected $hidden = ['tap_customer_id', 'tap_card_id', 'payment_agreement_id', 'fingerprint'];

    protected $casts = [
        'last_used_at' => 'datetime',
        'exp_month' => 'integer',
        'exp_year' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        if (!$this->exp_month || !$this->exp_year) {
            return false;
        }
        $year = $this->exp_year < 100 ? 2000 + $this->exp_year : $this->exp_year;

        return now()->startOfMonth()->gt(now()->setDate($year, $this->exp_month, 1)->startOfMonth());
    }
}
