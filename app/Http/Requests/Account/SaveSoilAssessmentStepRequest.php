<?php

namespace App\Http\Requests\Account;

use App\Models\SoilAssessmentType;
use App\Models\User;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveSoilAssessmentStepRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('status') && ($this->has('skip') || $this->has('selected_option_ids') || $this->has('other_type'))) {
            $this->merge(['status' => $this->boolean('skip') ? 'skipped' : 'answered']);
        }
    }

    public function rules(): array
    {
        $field = $this->field();
        $byId = $this->exists('selected_option_ids') || $this->exists('other_type');

        return [
            'revision' => ['required_without:expected_updated_at', 'integer', 'min:1'],
            'expected_updated_at' => ['required_without:revision', 'string', 'date_format:Y-m-d\\TH:i:s.u\\Z'],
            'status' => ['required', Rule::in(['answered', 'skipped'])],
            'assessment_type' => ['sometimes', 'string', Rule::in([$field])],
            'skip' => ['sometimes', 'boolean'],
            'answer' => $byId ? ['prohibited'] : ['required_if:status,answered', 'prohibited_if:status,skipped', 'nullable', ...SoilAssessmentOptions::answerRules($field)],
            ...(! $byId && SoilAssessmentOptions::isMultiple($field) ? ['answer.*' => SoilAssessmentOptions::answerItemRules($field)] : []),
            'selected_option_ids' => ['sometimes', 'array', 'list', 'max:100'],
            'selected_option_ids.*' => ['required', 'integer', 'min:1', 'distinct:strict'],
            'other_type' => ['sometimes', 'nullable', 'string', Rule::in(SoilAssessmentType::SPECIAL)],
            'reused_previous' => ['sometimes', 'boolean', 'declined_if:status,skipped'],
            'condition_confirmed' => SoilAssessmentOptions::needsConfirmation($field) ? ['sometimes', 'nullable', 'boolean'] : ['prohibited'],
            'next_step' => ['sometimes', 'integer', 'between:1,7'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), array_keys($this->rules())) as $field) {
                $validator->errors()->add($field, 'The '.$field.' field is not allowed.');
            }
            if ($this->has('skip') && $this->boolean('skip') !== ($this->input('status') === 'skipped')) {
                $validator->errors()->add('skip', __('soil_assessment.validation.status'));
            }
            if ($this->input('status') === 'skipped' && ($this->input('selected_option_ids', []) !== [] || $this->filled('other_type'))) {
                $validator->errors()->add('selected_option_ids', __('soil_assessment.validation.answer_skipped'));
            }
        }];
    }

    public function messages(): array
    {
        return [...SoilAssessmentOptions::answerMessages('answer'),
            'answer.required_if' => __('soil_assessment.validation.answer_required'),
            'answer.prohibited_if' => __('soil_assessment.validation.answer_skipped'),
            'condition_confirmed.prohibited' => __('soil_assessment.validation.confirmation_not_allowed')];
    }

    public function field(): string
    {
        return SoilAssessmentOptions::fieldForStep((int) $this->route('step'));
    }
}
