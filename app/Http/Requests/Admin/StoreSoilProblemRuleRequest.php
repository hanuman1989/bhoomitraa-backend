<?php

namespace App\Http\Requests\Admin;

use App\Models\SoilProblemRule;
use App\Services\SoilProblemRules\RuleConditionValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreSoilProblemRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-soil-problem-rules') ?? false;
    }

    protected function updating(): bool
    {
        return false;
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'soil_problem_id' => [$this->updating() ? 'sometimes' : 'required', 'integer', 'min:1', Rule::exists('soil_problems', 'id')],
            'conditions' => ['required', 'array'],
            'evidence_status' => ['sometimes', 'required', 'string', Rule::in(SoilProblemRule::EVIDENCE)],
            'source_id' => ['sometimes', 'nullable', 'integer', 'min:1', Rule::exists('knowledge_sources', 'id')],
            'source_reference' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Derived from the conditions by the backend; a client value is accepted and ignored.
            'input_type' => ['exclude'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $allowed = ['soil_problem_id', 'conditions', 'evidence_status', 'source_id', 'source_reference', 'input_type', '_method'];
            if ($this->updating()) {
                $allowed[] = 'updated_at';
            }
            foreach (array_diff(array_keys($this->all()), $allowed) as $field) {
                $validator->errors()->add($field, __('soil_problem_rules.validation.unknown_field', ['attribute' => $field]));
            }
            if ($validator->errors()->hasAny(['conditions', 'evidence_status'])) {
                return;
            }
            $evidence = $this->input('evidence_status', $this->route('soilProblemRule')?->evidence_status ?? 'suspected');
            foreach (app(RuleConditionValidator::class)->errors($this->input('conditions'), $evidence) as $key => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add($key, $message);
                }
            }
        }];
    }
}
