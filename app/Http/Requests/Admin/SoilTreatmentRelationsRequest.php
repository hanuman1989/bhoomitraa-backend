<?php

namespace App\Http\Requests\Admin;

use App\Models\SoilProblem;
use App\Models\SoilProblemTreatment;
use Illuminate\Validation\Rule;

class SoilTreatmentRelationsRequest extends SoilTreatmentWriteRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'problem_mappings' => ['sometimes', 'array', 'list'],
            'problem_mappings.*' => ['required', 'array:soil_problem_id,recommendation_type,allowed_evidence,applicability_conditions,sort_order,verification_status,is_active'],
            'problem_mappings.*.soil_problem_id' => ['required', 'integer', 'min:1', 'distinct'],
            'problem_mappings.*.recommendation_type' => ['sometimes', 'required', 'string', Rule::in(SoilProblemTreatment::RECOMMENDATION_TYPES)],
            'problem_mappings.*.allowed_evidence' => ['required', 'array', 'list', 'min:1'],
            'problem_mappings.*.allowed_evidence.*' => ['required', 'string', Rule::in(SoilProblemTreatment::EVIDENCE)],
            'problem_mappings.*.applicability_conditions' => ['sometimes', 'nullable', 'array', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value !== null) {
                    $fail(__('soil_treatments.validation.applicability'));
                }
            }],
            'problem_mappings.*.sort_order' => ['sometimes', 'integer', 'between:0,65535'],
            'problem_mappings.*.verification_status' => ['sometimes', 'required', 'string', Rule::in(SoilProblem::VERIFICATION_STATUSES)],
            'problem_mappings.*.is_active' => ['sometimes', 'boolean'],
            'fertilizer_ids' => ['sometimes', 'array', 'list'],
            'fertilizer_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }
}
