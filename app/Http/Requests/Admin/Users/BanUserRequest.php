<?php

namespace App\Http\Requests\Admin\Users;

use App\Enums\BanDurationEnum;
use App\Traits\RequestFailedValidationJsonResponse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The duration of a ban
 */
class BanUserRequest extends FormRequest
{
    use RequestFailedValidationJsonResponse;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['duration' => ['required', Rule::in(array_column(BanDurationEnum::cases(), 'value'))]];
    }
}
