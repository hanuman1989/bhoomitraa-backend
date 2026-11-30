<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/** Saves a Soil Assessment draft as an assessment. The revision must be the draft's current one. */
class FinalizeSoilAssessmentRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped activity and draft lookups (404 for other farmers). */
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        return ['revision' => ['required', 'integer', 'min:1']];
    }

    public function messages(): array
    {
        return ['revision' => __('soil_assessment.validation.revision')];
    }
}
