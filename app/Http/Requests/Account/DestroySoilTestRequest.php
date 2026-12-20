<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Deletes a report: `{"expected_updated_at": "…", "filter": "all"}`. `expected_updated_at` is the
 * report's `updated_at` from the last read; a newer change is a 409. `filter` (all by default, farm
 * or crop) is the history list the dialog shows; its first page comes back with the response.
 */
class DestroySoilTestRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped activity and report lookups (404 for other farmers). */
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        return [
            'expected_updated_at' => ['required', 'string'],
            'filter' => ['sometimes', 'string', Rule::in(['all', 'farm', 'crop'])],
        ];
    }

    public function messages(): array
    {
        return [
            'expected_updated_at' => __('soil_test.validation.expected_updated_at'),
            'filter' => __('soil_test.validation.filter'),
        ];
    }
}
