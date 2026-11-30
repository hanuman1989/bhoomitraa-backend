<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use App\Services\SoilAssessment\SoilAssessmentOptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Soil Assessment history: every answer, or one question's answers with `question`. */
class SoilAssessmentHistoryRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped activity lookup (404 for other farmers). */
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        return [
            'question' => ['sometimes', 'nullable', 'string', Rule::in(SoilAssessmentOptions::fields())],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return ['question' => __('soil_assessment.validation.question_invalid')];
    }
}
