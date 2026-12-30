<?php

namespace App\Enums;

use Illuminate\Support\Carbon;

/**
 * How long an account is banned.
 */
enum BanDurationEnum: string
{
    case ONE_WEEK = 'one_week';
    case TWO_WEEKS = 'two_weeks';
    case ONE_MONTH = 'one_month';
    case THREE_MONTHS = 'three_months';
    case SIX_MONTHS = 'six_months';
    case ONE_YEAR = 'one_year';
    case PERMANENT = 'permanent';

    /** Null = never. */
    public function expiresAt(Carbon $from): ?Carbon
    {
        return match ($this) {
            self::ONE_WEEK => $from->copy()->addWeek(),
            self::TWO_WEEKS => $from->copy()->addWeeks(2),
            self::ONE_MONTH => $from->copy()->addMonthNoOverflow(),
            self::THREE_MONTHS => $from->copy()->addMonthsNoOverflow(3),
            self::SIX_MONTHS => $from->copy()->addMonthsNoOverflow(6),
            self::ONE_YEAR => $from->copy()->addYearNoOverflow(),
            self::PERMANENT => null,
        };
    }

    public function label(string $locale): string
    {
        return __('ban_duration_'.$this->value, [], $locale);
    }
}
