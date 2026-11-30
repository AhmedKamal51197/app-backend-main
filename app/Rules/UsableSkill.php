<?php

namespace App\Rules;

use App\Models\Skill;
use Illuminate\Contracts\Validation\Rule;

/**
 * A skill uuid the current user may attach: an approved keyword, or a
 * pending one this same user suggested. Other users' pending keywords are
 * not usable until an admin approves them.
 */
class UsableSkill implements Rule
{
    public function passes($attribute, $value): bool
    {
        if (!is_string($value)) {
            return false;
        }

        $userId = request()->user()?->getAttribute('id');

        return Skill::query()
            ->where('uuid', $value)
            ->where(function ($query) use ($userId) {
                $query->where('status', Skill::STATUS_APPROVED);

                if ($userId) {
                    $query->orWhere('suggested_by', $userId);
                }
            })
            ->exists();
    }

    public function message(): string
    {
        return __('The selected skill is invalid');
    }
}
