<?php

namespace App\Http\Requests\Admin\Skill;

use App\Traits\RequestFailedValidationJsonResponse;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Approving a typed keyword: the admin may correct the text and add the
 * translation (the user typed one language only).
 */
class ApproveSkillRequest extends FormRequest
{
    use RequestFailedValidationJsonResponse;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title_ar' => ['sometimes', 'string', 'min:2', 'max:255'],
            'title_en' => ['sometimes', 'string', 'min:2', 'max:255'],
        ];
    }
}
