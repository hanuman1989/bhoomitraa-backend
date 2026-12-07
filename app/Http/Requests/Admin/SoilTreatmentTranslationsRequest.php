<?php

namespace App\Http\Requests\Admin;

use App\Models\SoilTreatment;

class SoilTreatmentTranslationsRequest extends SoilTreatmentWriteRequest
{
    protected function prepareForValidation(): void
    {
        $values = $this->input('translations');
        if (! is_array($values)) {
            return;
        }
        foreach ($values as &$fields) {
            if (! is_array($fields)) {
                continue;
            }
            foreach (SoilTreatment::TRANSLATABLE as $field) {
                if (array_key_exists($field, $fields) && is_string($fields[$field]) && trim($fields[$field]) === ''
                    && ! in_array($field, ['name', 'description'], true)) {
                    $fields[$field] = null;
                }
            }
        }
        unset($fields);
        $this->merge(['translations' => $values]);
    }

    public function rules(): array
    {
        $rules = [...parent::rules(), 'translations' => ['required', 'array:'.implode(',', array_keys(config('languages.supported')))],
            'translations.*' => ['required', 'array:'.implode(',', SoilTreatment::TRANSLATABLE)]];
        foreach (SoilTreatment::TRANSLATABLE as $field) {
            $max = match ($field) {
                'name' => 255, 'short_description' => 500, default => config('soil_treatments.text_max_length'),
            };
            $rules['translations.*.'.$field] = ['sometimes', in_array($field, ['name', 'description'], true) ? 'required' : 'nullable',
                'string', 'max:'.$max, 'not_regex:/<\s*\/?\s*[a-z][^>]*>/iu'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return ['translations.*.*.not_regex' => __('soil_treatments.validation.plain_text')];
    }
}
