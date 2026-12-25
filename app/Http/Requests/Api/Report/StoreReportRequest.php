<?php

namespace App\Http\Requests\Api\Report;

use App\Traits\RequestFailedValidationJsonResponse;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A class defines the store of the report request validator
 */
class StoreReportRequest extends FormRequest
{
    use RequestFailedValidationJsonResponse;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return auth()->check();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    /**
     * The freelancer app may send the id of its proposal instead of the project's:
     * read it as that proposal's project.
     */
    protected function prepareForValidation(): void
    {
        $id = $this->input('project_id');
        if ($id && !\App\Models\Project::query()->where('uuid', $id)->exists()) {
            $projectId = \App\Models\Proposal::query()->where('uuid', $id)->first()?->project?->uuid;
            if ($projectId) {
                $this->merge(['project_id' => $projectId]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255', 'min:3'],
            'body' => ['required', 'string', 'max:1000', 'min:10'],
            // What is reported (optional): type + its id, e.g. project + the project's id.
            'reportable_type' => ['nullable', 'string', 'in:project,service,portfolio,user'],
            'reportable_id' => ['nullable', 'required_with:reportable_type', 'string'],
            // shorthand for reportable_type=project
            'project_id' => ['nullable', 'string', 'exists:projects,uuid'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array
     */
    public function messages(): array
    {
        return [
            'body.required' => __('Body is required'),
            'body.string' => __('Body must be a string'),
            'body.min' => __('Body must be at least 10 characters'),
            'body.max' => __('Body must not exceed 1000 characters'),
        ];
    }

}
