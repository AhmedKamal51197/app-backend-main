<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A class defines the commission setting model with relations
 */
class CommissionSetting extends Model
{
    use HasUuid;
    use SoftDeletes;
    use HasFactory;

    protected $guarded = ['id'];

    /**
     * Keys whose value is a commission rate, stored as a fraction (0.12 = 12%).
     */
    public const RATE_KEYS = ['provider', 'seeker', 'seeker_renew'];

    /**
     * A rate as a fraction. A value above 1 was typed as a percentage (2 = 2%),
     * so it is read as value / 100 — a rate above 100% would take more than the price.
     */
    public static function normalizeRate(float $value): float
    {
        return $value > 1 ? $value / 100 : max(0.0, $value);
    }

    /**
     * The commission rate for a key as a fraction (0 when not set).
     */
    public static function rate(string $key): float
    {
        return self::normalizeRate((float) (self::query()->where('key', $key)->value('value') ?? 0));
    }

    /**
     * Rate keys always read as a fraction, wherever $setting->value is used.
     */
    public function getValueAttribute($value): mixed
    {
        if (in_array($this->attributes['key'] ?? null, self::RATE_KEYS, true) && $value !== null) {
            return self::normalizeRate((float) $value);
        }

        return $value;
    }

    /**
     * Saving a rate typed as a percentage (e.g. 2) stores the fraction (0.02).
     */
    public function setValueAttribute($value): void
    {
        $this->attributes['value'] = in_array($this->attributes['key'] ?? null, self::RATE_KEYS, true) && is_numeric($value)
            ? self::normalizeRate((float) $value)
            : $value;
    }
}
