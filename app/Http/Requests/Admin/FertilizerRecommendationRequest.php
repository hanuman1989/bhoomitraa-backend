<?php

namespace App\Http\Requests\Admin;

use App\Models\Crop;
use App\Models\FarmCropCycle;
use App\Models\FertilizerNutrient;
use App\Models\FertilizerRecommendation;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Validator;

/**
 * Create and update a fertilizer recommendation; both send the whole form. The service checks the
 * soil test levels against each nutrient's current standard.
 */
class FertilizerRecommendationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-crops') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->mergeIfMissing(['crop_variety_ids' => [], 'season_ids' => [], 'region_ids' => [], 'irrigation_condition' => null, 'knowledge_source_id' => null]);
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        $quantity = ['numeric', 'decimal:0,4', 'min:0', 'max:9999999999.9999'];

        return [
            'crop_id' => ['required', 'integer', Rule::in($this->cropIds())],
            'variety_scope' => ['required', Rule::in(FertilizerRecommendation::SCOPES)],
            'crop_variety_ids' => $this->selection('variety_scope'),
            'crop_variety_ids.*' => ['required', 'integer', 'distinct', $this->selectable('crop_varieties', 'varieties')->where('crop_id', $this->integer('crop_id'))],
            'season_scope' => ['required', Rule::in(FertilizerRecommendation::SCOPES)],
            'season_ids' => $this->selection('season_scope'),
            'season_ids.*' => ['required', 'integer', 'distinct', $this->selectable('seasons', 'seasons')],
            'region_scope' => ['required', Rule::in(FertilizerRecommendation::SCOPES)],
            'region_ids' => $this->selection('region_scope'),
            'region_ids.*' => ['required', 'integer', 'distinct', $this->selectable('regions', 'regions')->where('region_type', 'state')],
            'irrigation_condition' => ['nullable', Rule::in(FarmCropCycle::IRRIGATION_CONDITIONS)],
            'knowledge_source_id' => ['nullable', 'integer', Rule::exists('knowledge_sources', 'id')],
            'nutrients' => ['required', 'array', 'list', 'min:1'],
            'nutrients.*' => ['required', 'array:nutrient_code,unit_code,area_unit_code,general_quantity,levels'],
            'nutrients.*.nutrient_code' => ['required', 'string', 'distinct', Rule::in(FertilizerNutrient::doseCodes())],
            'nutrients.*.unit_code' => ['required', Rule::in(config('soil_test.fertilizers.recommendation_units'))],
            'nutrients.*.area_unit_code' => ['required', Rule::in(config('soil_test.fertilizers.recommendation_area_units'))],
            'nutrients.*.general_quantity' => ['required', ...$quantity],
            'nutrients.*.levels' => ['nullable', 'array'],
            'nutrients.*.levels.*' => ['nullable', ...$quantity],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), [...array_keys($this->rules()), '_method']) as $field) {
                $validator->errors()->add($field, __('fertilizer_recommendations.validation.unexpected_field'));
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return array_map(fn (string $key): string => __('fertilizer_recommendations.validation.'.$key), [
            'crop_id.in' => 'crop',
            'crop_variety_ids.min' => 'varieties_required',
            'crop_variety_ids.max' => 'varieties_not_allowed',
            'crop_variety_ids.*.exists' => 'variety',
            'season_ids.min' => 'seasons_required',
            'season_ids.max' => 'seasons_not_allowed',
            'season_ids.*.exists' => 'season',
            'region_ids.min' => 'regions_required',
            'region_ids.max' => 'regions_not_allowed',
            'region_ids.*.exists' => 'state',
            'nutrients.required' => 'nutrients_required',
            'nutrients.*.nutrient_code.distinct' => 'duplicate_nutrient',
            'nutrients.*.general_quantity.required' => 'general_required',
        ]);
    }

    /** @return list<string> IDs are needed for "specific" and refused for "all" */
    private function selection(string $scope): array
    {
        return ['present', 'array', 'list', $this->input($scope) === 'specific' ? 'min:1' : 'max:0'];
    }

    /** An active record, or one this recommendation already has (it may have been deactivated since). */
    private function selectable(string $table, string $relation): Exists
    {
        $saved = $this->recommendation()?->{$relation}->modelKeys() ?? [];

        return Rule::exists($table, 'id')->where(fn (Builder $query): Builder => $query->where('is_active', true)->orWhereIn('id', $saved));
    }

    /** @return list<int> the published crops, and the saved one */
    private function cropIds(): array
    {
        $saved = $this->recommendation()?->crop_id;

        return [...Crop::query()->published()->setEagerLoads([])->get()->modelKeys(), ...($saved === null ? [] : [$saved])];
    }

    private function recommendation(): ?FertilizerRecommendation
    {
        return $this->route('fertilizerRecommendation');
    }
}
