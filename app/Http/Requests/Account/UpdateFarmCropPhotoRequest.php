<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class UpdateFarmCropPhotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        return [
            'photo_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'before_or_equal:'.now(config('crop_timeline.timezone'))->toDateString()],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'farm_crop_cycle_id' => ['prohibited'], 'activity_id' => ['prohibited'], 'image' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return ['photo_date.*' => __('photos.invalid_date'), 'notes.*' => __('photos.invalid_notes'), 'image.*' => __('photos.immutable'), 'farm_crop_cycle_id.*' => __('photos.immutable'), 'activity_id.*' => __('photos.immutable')];
    }
}
