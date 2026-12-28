<?php

namespace App\Http\Requests\Api\Service;

use Illuminate\Foundation\Http\FormRequest;

class AddServicePackageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'min:1'],
            'days' => ['required', 'numeric', 'min:1'],
            'unlimited_revisions' => ['sometimes', 'boolean'],
            'revisions' => ['nullable', 'numeric', 'min:1'],
            'feature_ids' => ['sometimes', 'array'],
            'feature_ids.*' => ['string', 'exists:features,uuid'],
        ];
    }
}
