<?php

namespace App\Http\Requests\Admin;

use App\Models\SoilProblem;
use App\Models\SoilTreatment;
use Illuminate\Validation\Rule;

class SoilTreatmentBasicDetailsRequest extends SoilTreatmentWriteRequest
{
    protected function prepareForValidation(): void
    {
        $timing = $this->input('application_timing', $this->route('soilTreatment')?->application_timing);
        if (in_array($timing, SoilTreatment::TIMINGS, true) && ! in_array($timing, SoilTreatment::RELATIVE_TIMINGS, true)) {
            $this->merge(['application_days' => null]);
        }
    }

    public function rules(): array
    {
        $treatment = $this->route('soilTreatment');
        $required = $treatment === null ? ['required'] : ['sometimes', 'required'];

        return [
            ...parent::rules(),
            'slug' => [...$required, 'string', 'max:150', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', Rule::unique('soil_treatments', 'slug')->ignore($treatment)],
            'treatment_type' => [...$required, 'string', Rule::in(SoilTreatment::TYPES)],
            'application_timing' => [...$required, 'string', Rule::in(SoilTreatment::TIMINGS)],
            'application_days' => ['sometimes', 'nullable', 'integer', 'between:1,65535'],
            'requires_soil_test' => ['sometimes', 'boolean'],
            'requires_expert_review' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'between:0,65535'],
            'verification_status' => ['sometimes', 'required', 'string', Rule::in(SoilProblem::VERIFICATION_STATUSES)],
            'requested_is_active' => ['sometimes', 'boolean'],
        ];
    }
}
