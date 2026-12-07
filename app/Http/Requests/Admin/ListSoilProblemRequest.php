<?php

namespace App\Http\Requests\Admin;

use App\Models\SoilProblem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSoilProblemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-soil-problems') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $active = $this->input('is_active');
        if (in_array($active, ['true', 'false'], true)) {
            $this->merge(['is_active' => $active === 'true']);
        }
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'problem_type' => ['sometimes', 'string', Rule::in(SoilProblem::TYPES)],
            'verification_status' => ['sometimes', 'string', Rule::in(SoilProblem::VERIFICATION_STATUSES)],
            'is_active' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
