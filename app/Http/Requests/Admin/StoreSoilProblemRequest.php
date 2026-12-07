<?php

namespace App\Http\Requests\Admin;

use App\Models\SoilProblem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreSoilProblemRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! ($this->user()?->can('manage-soil-problems') ?? false)) {
            return false;
        }
        $current = $this->route('soilProblem')?->verification_status ?? 'pending';

        return ! $this->has('verification_status') || $this->input('verification_status') === $current
            || $this->user()->can('verify-soil-problems');
    }

    protected function prepareForValidation(): void
    {
        $translations = $this->input('translations');
        if (! is_array($translations)) {
            return;
        }
        foreach ($translations as &$fields) {
            if (! is_array($fields)) {
                continue;
            }
            foreach (SoilProblem::TRANSLATABLE as $field) {
                if (isset($fields[$field]) && is_string($fields[$field])) {
                    $fields[$field] = trim($fields[$field]);
                    if (! in_array($field, ['name', 'description'], true) && $fields[$field] === '') {
                        $fields[$field] = null;
                    }
                }
            }
        }
        unset($fields);
        $this->merge(['translations' => $translations]);
    }

    protected function updating(): bool
    {
        return false;
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        $required = $this->updating() ? ['sometimes', 'required'] : ['required'];
        $problem = $this->route('soilProblem');
        $locales = array_keys(config('languages.supported'));
        $rules = [
            'slug' => [...$required, 'string', 'max:150', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', Rule::unique('soil_problems', 'slug')->ignore($problem)],
            'problem_type' => [...$required, 'string', Rule::in(SoilProblem::TYPES)],
            'default_priority' => ['sometimes', 'required', 'string', Rule::in(SoilProblem::PRIORITIES)],
            'sort_order' => ['sometimes', 'integer', 'between:0,65535'],
            'verification_status' => ['sometimes', 'required', 'string', Rule::in(SoilProblem::VERIFICATION_STATUSES)],
            'is_active' => ['sometimes', 'boolean'],
            'image' => ['sometimes', 'nullable', ...SaveSoilProblemImageRequest::imageRules()],
            'remove_image' => ['sometimes', 'boolean'],
            'translations' => [...$required, 'array:'.implode(',', $locales)],
            'translations.*' => ['required', 'array:'.implode(',', SoilProblem::TRANSLATABLE)],
        ];
        foreach (SoilProblem::TRANSLATABLE as $field) {
            $presence = in_array($field, ['name', 'description'], true) ? $required : ['sometimes', 'nullable'];
            $max = match ($field) {
                'name' => 255,
                'short_description' => 500,
                default => config('soil_problems.text_max_length'),
            };
            $rules['translations.*.'.$field] = [...$presence, 'string', 'max:'.$max, 'not_regex:/<\s*\/?\s*[a-z][^>]*>/iu'];
        }
        if (! $this->updating()) {
            foreach ($locales as $locale) {
                $rules['translations.'.$locale] = ['required', 'array:'.implode(',', SoilProblem::TRANSLATABLE)];
            }
        }

        return $rules;
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $allowed = ['slug', 'problem_type', 'default_priority', 'sort_order', 'verification_status', 'is_active', 'translations', 'image', 'remove_image', '_method'];
            foreach (array_diff(array_keys($this->all()), $allowed) as $field) {
                $validator->errors()->add($field, __('soil_problems.validation.unknown_field', ['attribute' => $field]));
            }
            if ($this->hasFile('image') && $this->boolean('remove_image')) {
                $validator->errors()->add('remove_image', __('soil_problems.validation.image_conflict'));
            }
        }];
    }

    public function messages(): array
    {
        return [
            'slug.regex' => __('soil_problems.validation.slug'),
            'slug.unique' => __('soil_problems.validation.unique_slug'),
            'translations.*.name.required' => __('soil_problems.validation.name'),
            'translations.*.description.required' => __('soil_problems.validation.description'),
            'translations.*.*.not_regex' => __('soil_problems.validation.plain_text'),
            'translations.en.required' => __('soil_problems.validation.language', ['locale' => 'en']),
            'translations.hi.required' => __('soil_problems.validation.language', ['locale' => 'hi']),
        ];
    }
}
