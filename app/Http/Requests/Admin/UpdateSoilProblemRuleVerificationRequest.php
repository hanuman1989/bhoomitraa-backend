<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSoilProblemRuleVerificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ($this->user()?->can('manage-soil-problem-rules') ?? false)
            && $this->user()->can('verify-soil-problem-rules');
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::in(['verified', 'rejected', 'outdated'])],
            'reason' => ['nullable', 'string', 'max:1000', 'required_if:status,rejected'],
        ];
    }

    public function messages(): array
    {
        return ['reason.required_if' => __('soil_problem_rules.validation.reason_required')];
    }
}
