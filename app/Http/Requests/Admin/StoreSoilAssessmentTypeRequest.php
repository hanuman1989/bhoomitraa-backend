<?php

namespace App\Http\Requests\Admin;

use App\Models\SoilAssessmentType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreSoilAssessmentTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-soil-assessment-types') ?? false;
    }

    public function rules(): array
    {
        $rules = [
            'assessment_type' => ['required', 'string', Rule::in(SoilAssessmentType::CATEGORIES)],
            'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:[_-][a-z0-9]+)*$/D',
                Rule::unique('soil_assessment_types', 'slug')->where('assessment_type', $this->input('assessment_type'))],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:4294967295'],
            'status' => ['sometimes', 'boolean'],
            'translations' => ['required', 'array:'.implode(',', array_keys(config('languages.supported')))],
            'translations.*' => ['required', 'array:title,short_description,description'],
            'translations.*.title' => ['required', 'string', 'max:150'],
            'translations.*.short_description' => ['sometimes', 'nullable', 'string', 'max:16000'],
            'translations.*.description' => ['sometimes', 'nullable', 'string', 'max:16000'],
        ];
        foreach (['en', 'hi'] as $locale) {
            $rules["translations.$locale"] = ['required', 'array:title,short_description,description'];
            $rules["translations.$locale.title"] = ['required', 'string', 'max:150'];
        }

        return $rules;
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), ['assessment_type', 'slug', 'sort_order', 'status', 'translations', '_method']) as $field) {
                $validator->errors()->add($field, 'The '.$field.' field is not allowed.');
            }
        }];
    }
}
