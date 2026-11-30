<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Saves one Soil Assessment question (steps 1–6). Only that step's answer is accepted. */
class SaveSoilAssessmentStepRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped activity and draft lookups (404 for other farmers). */
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        $field = $this->field();

        return [
            'revision' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'string', Rule::in(['answered', 'skipped'])],
            'answer' => ['required_if:status,answered', 'prohibited_if:status,skipped', 'nullable', ...SoilAssessmentOptions::answerRules($field)],
            ...(SoilAssessmentOptions::isMultiple($field) ? ['answer.*' => SoilAssessmentOptions::answerItemRules($field)] : []),
            'reused_previous' => ['sometimes', 'boolean', 'declined_if:status,skipped'],
            // Steps 5–6 ask whether the earlier condition still applies before an answer is reused.
            'condition_confirmed' => SoilAssessmentOptions::needsConfirmation($field) ? ['sometimes', 'nullable', 'boolean'] : ['prohibited'],
            'next_step' => ['sometimes', 'integer', 'between:1,'.SoilAssessmentOptions::REVIEW_STEP],
        ];
    }

    public function messages(): array
    {
        return [
            ...SoilAssessmentOptions::answerMessages('answer'),
            'revision' => __('soil_assessment.validation.revision'),
            'status' => __('soil_assessment.validation.status'),
            'answer.required_if' => __('soil_assessment.validation.answer_required'),
            'answer.prohibited_if' => __('soil_assessment.validation.answer_skipped'),
            'reused_previous.declined_if' => __('soil_assessment.validation.reuse_skipped'),
            'condition_confirmed.prohibited' => __('soil_assessment.validation.confirmation_not_allowed'),
            'next_step' => __('soil_assessment.validation.step_invalid'),
        ];
    }

    public function field(): string
    {
        return SoilAssessmentOptions::fieldForStep((int) $this->route('step'));
    }
}
