<?php

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Rule;

class UpdateSoilAssessmentTypeRequest extends StoreSoilAssessmentTypeRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        foreach (['assessment_type', 'slug', 'translations'] as $key) {
            $rules[$key][0] = 'sometimes';
        }
        $option = $this->route('soilAssessmentType');
        $rules['slug'] = ['sometimes', 'required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:[_-][a-z0-9]+)*$/D',
            Rule::unique('soil_assessment_types', 'slug')->where('assessment_type', $this->input('assessment_type', $option->assessment_type))->ignore($option)];
        $rules['translations.*.title'] = ['sometimes', 'required', 'string', 'max:150'];
        foreach (['en', 'hi'] as $locale) {
            unset($rules["translations.$locale"], $rules["translations.$locale.title"]);
        }

        return $rules;
    }
}
