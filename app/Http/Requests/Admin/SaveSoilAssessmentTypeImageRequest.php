<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class SaveSoilAssessmentTypeImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-soil-assessment-types') ?? false;
    }

    public function rules(): array
    {
        return ['image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:5120']];
    }
}
