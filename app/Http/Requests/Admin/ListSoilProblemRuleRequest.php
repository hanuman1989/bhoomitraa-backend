<?php

namespace App\Http\Requests\Admin;

use App\Models\SoilProblem;
use App\Models\SoilProblemRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSoilProblemRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-soil-problem-rules') ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['is_active', 'needs_attention'] as $field) {
            if (in_array($this->input($field), ['true', 'false'], true)) {
                $this->merge([$field => $this->input($field) === 'true']);
            }
        }
        if ($this->filled('uses_option_id') && ! is_array($this->input('uses_option_id'))) {
            $this->merge(['uses_option_id' => [$this->input('uses_option_id')]]);
        }
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'soil_problem_id' => ['sometimes', 'integer', 'min:1'],
            'problem_type' => ['sometimes', 'string', Rule::in(SoilProblem::TYPES)],
            'input_type' => ['sometimes', 'string', Rule::in(SoilProblemRule::INPUT_TYPES)],
            'evidence_status' => ['sometimes', 'string', Rule::in(SoilProblemRule::EVIDENCE)],
            'verification_status' => ['sometimes', 'string', Rule::in(SoilProblemRule::VERIFICATION_STATUSES)],
            'is_active' => ['sometimes', 'boolean'],
            'uses_option_id' => ['sometimes', 'array', 'list', 'max:20'],
            'uses_option_id.*' => ['integer', 'min:1'],
            'needs_attention' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
