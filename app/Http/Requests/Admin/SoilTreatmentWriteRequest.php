<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SoilTreatmentWriteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-soil-treatments') ?? false;
    }

    public function rules(): array
    {
        return $this->route('soilTreatment') === null ? [] : [
            'expected_updated_at' => ['required', 'string', 'date_format:Y-m-d\TH:i:s.u\Z'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $roots = array_unique(array_map(fn (string $key): string => explode('.', $key)[0], array_keys($this->rules())));
            foreach (array_diff(array_keys($this->all()), [...$roots, '_method']) as $field) {
                $validator->errors()->add($field, __('soil_treatments.validation.unknown', ['field' => $field]));
            }
        }];
    }
}
