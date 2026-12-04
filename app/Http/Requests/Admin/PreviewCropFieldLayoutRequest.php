<?php

namespace App\Http\Requests\Admin;

use App\Services\CropFieldLayoutOptions;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class PreviewCropFieldLayoutRequest extends SaveCropFieldLayoutConfigurationRequest
{
    public function rules(): array
    {
        return ['layout_type' => ['required', Rule::in(array_keys(CropFieldLayoutOptions::layouts()))],
            'configuration' => ['present', 'array']];
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach (CropFieldLayoutOptions::configurationErrors($this->input('layout_type'), $this->input('configuration')) as $field => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add($field, $message);
                }
            }
        }];
    }
}
