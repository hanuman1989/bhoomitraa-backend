<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use App\Services\SoilTest\SoilTestParameters;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Adds, corrects or removes results of a report, keyed by parameter code:
 * `{"results": {"nitrogen": {"reported_value": "210", "unit_code": "kg_ha"}, "boron": {"remove": true}},
 *   "expected_updated_at": "…", "confirm_shared_correction": false}`.
 * Unlisted results stay unchanged. `expected_updated_at` is the report's `updated_at` from the
 * last read; a newer change is a 409. `extraction_attempt_id` (optional) confirms the report's
 * reading: it must be the stored attempt (else 409), and the saved rows record where they came from.
 */
class UpdateSoilTestResultsRequest extends FormRequest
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
            'confirm_shared_correction' => ['sometimes', 'boolean'],
            'extraction_attempt_id' => ['sometimes', 'nullable', 'uuid'],
            ...SoilTestParameters::rules((array) $this->input('results', []), removable: true),
            'results' => ['required', 'array', 'min:1', 'array:'.implode(',', SoilTestParameters::codes())],
        ];
    }

    public function messages(): array
    {
        return [
            ...SoilTestParameters::messages(),
            'results.required' => __('soil_test.validation.results_required'),
            'results.min' => __('soil_test.validation.results_required'),
            'results.*.remove' => __('soil_test.validation.parameter_invalid'),
            'expected_updated_at' => __('soil_test.validation.expected_updated_at'),
            'extraction_attempt_id' => __('soil_test.validation.extraction_attempt_id'),
        ];
    }
}
