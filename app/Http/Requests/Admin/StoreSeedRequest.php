<?php

namespace App\Http\Requests\Admin;

use App\Models\CropVariety;
use App\Models\Seed;
use App\Services\SeedOptions;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreSeedRequest extends SaveSeedMediaRequest
{
    public function rules(): array
    {
        $seed = $this->route('seed');
        $partial = $this instanceof UpdateSeedRequest;
        $rules = [
            'crop_id' => ['required', 'integer', 'min:1', Rule::exists('crops', 'id')],
            'crop_variety_id' => ['nullable', 'integer', 'min:1', Rule::exists('crop_varieties', 'id')],
            'slug' => ['required', 'string', 'max:220', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', Rule::unique('seeds', 'slug')->ignore($seed?->id)],
            'producer_name' => ['nullable', 'string', 'max:200'], 'brand_name' => ['nullable', 'string', 'max:150'],
            'material_type' => ['required', Rule::in(SeedOptions::MATERIALS)],
            'treatment_status' => ['nullable', Rule::in(SeedOptions::TREATMENTS)],
            'default_unit_code' => ['required', Rule::in(SeedOptions::UNITS)],
            'thousand_unit_weight_g' => ['nullable', 'numeric', 'decimal:0,3', 'gt:0', 'max:99999999999.999'],
            'germination_reference_pct' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:100'],
            'sort_order' => ['integer', 'min:0', 'max:4294967295'], 'is_active' => ['boolean'],
            'translations' => ['required', 'array:'.implode(',', array_keys(config('languages.supported'))), 'min:1'],
        ];
        if ($partial) {
            foreach ($rules as &$rule) {
                array_unshift($rule, 'sometimes');
            }
            unset($rule);
        }

        return [...parent::rules(), ...$rules,
            'translations.*' => ['required', 'array:name,description'],
            'translations.*.name' => ['sometimes', 'required', 'string', 'max:200'],
            'translations.*.description' => ['sometimes', 'nullable', 'string', 'max:16000'],
            ...($partial ? [] : ['translations.'.config('languages.default') => ['required', 'array:name,description'],
                'translations.'.config('languages.default').'.name' => ['required', 'string', 'max:200']])];
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $existing = $this->route('seed');
            $seed = $existing instanceof Seed ? clone $existing : new Seed;
            $seed->fill(Arr::only($validator->getData(), $seed->getFillable()));
            if ($seed->crop_variety_id !== null && ! CropVariety::query()->whereKey($seed->crop_variety_id)->where('crop_id', $seed->crop_id)->exists()) {
                $validator->errors()->add('crop_variety_id', __('seeds.validation.variety'));
            }
            if (! in_array($seed->default_unit_code, SeedOptions::units($seed->material_type), true)) {
                $validator->errors()->add('default_unit_code', __('seeds.validation.unit'));
            }
            if ($seed->thousand_unit_weight_g !== null && SeedOptions::basis($seed->material_type) !== 'weight') {
                $validator->errors()->add('thousand_unit_weight_g', __('seeds.validation.weight'));
            }
            $savedLocales = $existing instanceof Seed ? $existing->translations()->pluck('locale')->all() : [];
            foreach ($this->input('translations', []) as $locale => $fields) {
                if (! in_array($locale, $savedLocales, true) && blank($fields['name'] ?? null)) {
                    $validator->errors()->add('translations.'.$locale.'.name', __('seeds.validation.name'));
                }
            }
        }];
    }
}
