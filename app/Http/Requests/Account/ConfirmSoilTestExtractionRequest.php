<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use App\Services\SoilTest\SoilTestParameters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Verify & Save of a report reading. Results are keyed by parameter code and checked with the same
 * rules as manual entry, so errors read `results.soil_ph.reported_value`:
 *
 * `{"attempt_id": "…", "report_revision": "…", "confirmed": true,
 *   "metadata": {"test_date": "2024-04-24", "laboratory_name": "…"},
 *   "results": {"soil_ph": {"reported_value": "8.40", "unit_code": null, "reporting_basis": null}}}`
 *
 * Only filled values are sent; omitted parameters keep what the report has. Where a value came from
 * is decided by the server, never by the request.
 */
class ConfirmSoilTestExtractionRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped activity and report lookups (404 for other farmers). */
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        $today = now(config('crop_timeline.timezone'))->toDateString();

        return [
            'attempt_id' => ['required', 'uuid'],
            'report_revision' => ['required', 'string'],
            'confirmed' => ['required', 'accepted'],
            'confirm_shared_correction' => ['sometimes', 'boolean'],
            'metadata' => ['sometimes', 'array:test_date,sample_collected_at,laboratory_name,report_number'],
            'metadata.test_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'metadata.sample_collected_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'metadata.laboratory_name' => ['nullable', 'string', 'max:200'],
            'metadata.report_number' => ['nullable', 'string', 'max:100'],
            ...SoilTestParameters::rules((array) $this->input('results', []), removable: false),
            'results' => ['required', 'array', 'min:1', 'array:'.implode(',', SoilTestParameters::codes())],
        ];
    }

    /** A sample is not collected after it was tested. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $tested = $this->input('metadata.test_date');
            $sampled = $this->input('metadata.sample_collected_at');
            if (is_string($tested) && is_string($sampled) && $sampled > $tested) {
                $validator->errors()->add('metadata.sample_collected_at', __('soil_test.validation.sample_date'));
            }
        }];
    }

    public function messages(): array
    {
        return [
            ...SoilTestParameters::messages(),
            'attempt_id' => __('soil_test_extraction.validation.attempt_id'),
            'report_revision' => __('soil_test_extraction.validation.attempt_id'),
            'confirmed' => __('soil_test_extraction.validation.confirmed'),
            'results.required' => __('soil_test_extraction.validation.results_required'),
            'results.min' => __('soil_test_extraction.validation.results_required'),
            'metadata.test_date' => __('soil_test.validation.test_date'),
            'metadata.sample_collected_at' => __('soil_test.validation.sample_date'),
            'metadata.laboratory_name' => __('soil_test.validation.laboratory_max', ['max' => 200]),
        ];
    }
}
