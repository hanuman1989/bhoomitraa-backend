<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/**
 * Persists review notes. Navigation and an unsaved choice are echoed for the current client only;
 * resume is derived from completed_step. Nothing is marked answered.
 */
class UpdateSoilAssessmentProgressRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped activity and draft lookups (404 for other farmers). */
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('notes'))) {
            $notes = Str::trim($this->input('notes'));
            $this->merge(['notes' => $notes === '' ? null : $notes]);
        }
    }

    /** Notes are plain text; the API returns them as data and the client escapes them on output. */
    public function rules(): array
    {
        $field = SoilAssessmentOptions::fieldForStep((int) $this->input('current_step'));

        return [
            'revision' => ['required_without:expected_updated_at', 'integer', 'min:1'],
            'expected_updated_at' => ['required_without:revision', 'string', 'date_format:Y-m-d\\TH:i:s.u\\Z'],
            'current_step' => ['required', 'integer', 'between:1,'.SoilAssessmentOptions::REVIEW_STEP],
            // An in-progress choice belongs to a question step; Review & Save has none.
            'selection' => $field === null ? ['prohibited'] : ['sometimes', 'nullable', ...SoilAssessmentOptions::answerRules($field)],
            ...($field !== null && SoilAssessmentOptions::isMultiple($field) ? ['selection.*' => SoilAssessmentOptions::answerItemRules($field)] : []),
            'notes' => ['sometimes', 'nullable', 'string', 'max:'.config('soil_assessment.notes_max_length')],
        ];
    }

    public function messages(): array
    {
        return [
            ...SoilAssessmentOptions::answerMessages('selection'),
            'revision' => __('soil_assessment.validation.revision'),
            'current_step' => __('soil_assessment.validation.step_invalid'),
            'notes.max' => __('soil_assessment.validation.notes_max', ['max' => config('soil_assessment.notes_max_length')]),
        ];
    }
}
