<?php

namespace App\Http\Requests\Admin;

use App\Models\FertilizerRecommendationNutrient;
use App\Models\SoilTestStandard;
use App\Models\SoilTestStandardRange;
use App\Services\SoilTest\SoilTestParameters;
use App\Services\SoilTest\SoilTestStandardService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A soil test standard with its ranges, regions and nutrients. The unit, basis, method, statuses
 * and nutrients allowed depend on the parameter (config/soil_test.php), which never changes on update.
 */
class StoreSoilTestStandardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-crops') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->mergeIfMissing(['test_method' => null, 'region_ids' => [], 'knowledge_source_id' => null, 'review_notes' => null, 'nutrient_codes' => []]);
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        $parameter = config('soil_test.parameters.'.$this->parameterCode(), []);
        $specific = $this->input('region_scope') === 'specific';
        $hasNutrient = ($parameter['nutrient_code'] ?? null) !== null;

        return [
            'parameter_code' => ['required', 'string', Rule::in($this->standard() === null ? SoilTestParameters::codes() : [$this->standard()->parameter_code])],
            'unit_code' => ['required', 'string', Rule::in($parameter['units'] ?? [])],
            'reporting_basis' => ['required', 'string', Rule::in($parameter['standard_bases'] ?? [])],
            'test_method' => ['nullable', 'string', Rule::in($parameter['methods'] ?? [])],
            'region_scope' => ['required', Rule::in(SoilTestStandard::REGION_SCOPES)],
            'region_ids' => ['present', 'array', 'list', $specific ? 'min:1' : 'max:0'],
            'region_ids.*' => ['required', 'integer', 'distinct', Rule::exists('regions', 'id')->where('region_type', 'state')],
            'knowledge_source_id' => ['nullable', 'integer', Rule::exists('knowledge_sources', 'id')],
            'review_notes' => ['nullable', 'string', 'max:5000'],
            'nutrient_codes' => ['present', 'array', 'list', ...($hasNutrient ? [] : ['max:0'])],
            'nutrient_codes.*' => ['required', 'string', 'distinct', Rule::in(FertilizerRecommendationNutrient::doseCodes())],
            'ranges' => ['required', 'array', 'list', 'min:1'],
            'ranges.*' => ['required', 'array:status_code,min_value,min_operator,max_value,max_operator,light_override'],
            'ranges.*.status_code' => ['required', 'string', 'distinct', Rule::in($parameter['statuses'] ?? [])],
            'ranges.*.min_value' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:9999999999.9999', 'required_with:ranges.*.min_operator'],
            'ranges.*.min_operator' => ['nullable', Rule::in(SoilTestStandardRange::MIN_OPERATORS), 'required_with:ranges.*.min_value'],
            'ranges.*.max_value' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:9999999999.9999', 'required_with:ranges.*.max_operator'],
            'ranges.*.max_operator' => ['nullable', Rule::in(SoilTestStandardRange::MAX_OPERATORS), 'required_with:ranges.*.max_value'],
            'ranges.*.light_override' => ['nullable', Rule::in(config('soil_test.lights'))],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), [...array_keys($this->rules()), '_method']) as $field) {
                $validator->errors()->add($field, __('soil_test_standards.validation.unexpected_field'));
            }
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $ranges = array_map(fn (array $range): array => [...$range, 'min_value' => $range['min_value'] ?? null, 'max_value' => $range['max_value'] ?? null],
                $validator->getData()['ranges']);
            foreach (app(SoilTestStandardService::class)->rangeErrors($ranges) as $field => $message) {
                $validator->errors()->add($field, $message);
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'parameter_code.in' => __('soil_test_standards.validation.parameter'),
            'region_ids.min' => __('soil_test_standards.validation.regions_required'),
            'region_ids.max' => __('soil_test_standards.validation.regions_not_allowed'),
            'region_ids.*.exists' => __('soil_test_standards.validation.state_required'),
            'nutrient_codes.max' => __('soil_test_standards.validation.nutrients_not_allowed'),
            'ranges.*.status_code.in' => __('soil_test_standards.validation.status'),
            'ranges.*.min_value.required_with' => __('soil_test_standards.validation.operator_pair'),
            'ranges.*.min_operator.required_with' => __('soil_test_standards.validation.operator_pair'),
            'ranges.*.max_value.required_with' => __('soil_test_standards.validation.operator_pair'),
            'ranges.*.max_operator.required_with' => __('soil_test_standards.validation.operator_pair'),
        ];
    }

    protected function standard(): ?SoilTestStandard
    {
        $standard = $this->route('soilTestStandard');

        return $standard instanceof SoilTestStandard ? $standard : null;
    }

    /** The saved parameter on update; on create the requested one. */
    private function parameterCode(): string
    {
        $requested = $this->input('parameter_code');

        return $this->standard()?->parameter_code ?? (is_string($requested) ? $requested : '');
    }
}
