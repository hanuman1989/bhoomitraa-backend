<?php

namespace App\Http\Requests\Admin;

use App\Models\SoilProblem;
use App\Models\SoilTreatment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSoilTreatmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-soil-treatments') ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (in_array($this->input('is_active'), ['false', 'true'], true)) {
            $this->merge(['is_active' => $this->input('is_active') === 'true']);
        }
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'treatment_type' => ['sometimes', 'string', Rule::in(SoilTreatment::TYPES)],
            'application_timing' => ['sometimes', 'string', Rule::in(SoilTreatment::TIMINGS)],
            'verification_status' => ['sometimes', 'string', Rule::in(SoilProblem::VERIFICATION_STATUSES)],
            'is_active' => ['sometimes', 'boolean'],
            'setup_status' => ['sometimes', 'string', Rule::in(SoilTreatment::SETUP_STATUSES)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
