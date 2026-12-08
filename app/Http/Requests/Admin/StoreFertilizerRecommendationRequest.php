<?php

namespace App\Http\Requests\Admin;

use App\Models\FertilizerRecommendation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreFertilizerRecommendationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-crops') ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->route('fertilizerRecommendation') instanceof FertilizerRecommendation) {
            $this->mergeIfMissing(['variety_scope' => 'all', 'season_scope' => 'all', 'irrigation_condition' => null]);
        }
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'crop_id' => ['required', 'integer', 'min:1', Rule::exists('crops', 'id')],
            'variety_scope' => ['required', Rule::in(FertilizerRecommendation::VARIETY_SCOPES)],
            'crop_variety_ids' => ['required_if:variety_scope,specific', 'array', 'list'],
            'crop_variety_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'season_scope' => ['required', Rule::in(FertilizerRecommendation::SEASON_SCOPES)],
            'season_ids' => ['required_if:season_scope,specific', 'array', 'list'],
            'season_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'region_scope' => ['required', Rule::in(FertilizerRecommendation::REGION_SCOPES)],
            'region_ids' => ['required_if:region_scope,specific', 'array', 'list'],
            'region_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'irrigation_condition' => ['present', 'nullable', Rule::in(FertilizerRecommendation::IRRIGATION_CONDITIONS)],
            'is_verified' => ['sometimes', 'required', 'boolean'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            ...FertilizerRecommendation::nutrientRules(),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), [...array_keys($this->rules()), '_method']) as $field) {
                $validator->errors()->add($field, __('fertilizer_recommendations.unexpected_field'));
            }
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $existing = $this->route('fertilizerRecommendation');
            $candidate = $existing instanceof FertilizerRecommendation ? clone $existing : new FertilizerRecommendation;
            $candidate->fill(Arr::only($validator->getData(), $candidate->getFillable()));
            foreach ($candidate->validationErrors($validator->getData()) as $field => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add($field, $message);
                }
            }
        }];
    }

    public function messages(): array
    {
        return FertilizerRecommendation::validationMessages();
    }
}
