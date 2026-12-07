<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSoilProblemRuleActivationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ($this->user()?->can('manage-soil-problem-rules') ?? false)
            && $this->user()->can('verify-soil-problem-rules');
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return ['is_active' => ['required', 'boolean']];
    }
}
