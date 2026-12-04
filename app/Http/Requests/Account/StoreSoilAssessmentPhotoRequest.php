<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/** One photo for a Soil Assessment draft. The type is checked from the file contents, not only its name. */
class StoreSoilAssessmentPhotoRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped activity and draft lookups (404 for other farmers). */
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        $extensions = implode(',', config('soil_assessment.photos.extensions'));

        return [
            'revision' => ['required_without:expected_updated_at', 'integer', 'min:1'],
            'expected_updated_at' => ['required_without:revision', 'string', 'date_format:Y-m-d\\TH:i:s.u\\Z'],
            'photo' => ['required', 'file', 'image', 'mimes:'.$extensions, 'extensions:'.$extensions, 'max:'.config('soil_assessment.photos.max_kb')],
        ];
    }

    public function messages(): array
    {
        return [
            'revision' => __('soil_assessment.validation.revision'),
            'photo.required' => __('soil_assessment.validation.photo_required'),
            'photo.max' => __('soil_assessment.validation.photo_size', ['max' => config('soil_assessment.photos.max_kb')]),
            'photo' => __('soil_assessment.validation.photo_invalid'),
        ];
    }
}
