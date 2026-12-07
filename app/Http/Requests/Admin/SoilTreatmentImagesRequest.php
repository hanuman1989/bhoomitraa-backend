<?php

namespace App\Http\Requests\Admin;

use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

class SoilTreatmentImagesRequest extends SoilTreatmentWriteRequest
{
    public function rules(): array
    {
        $max = config('soil_treatments.images.max_files');

        return [
            ...parent::rules(),
            'images' => ['sometimes', 'array', 'max:'.$max],
            'images.*' => ['required', 'bail', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp',
                'max:'.config('soil_treatments.images.max_kb'),
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }
                    $size = @getimagesize($value->getPathname());
                    if ($size === false || config('soil_treatments.images.max_pixels') < $size[0] * $size[1] || ! function_exists('imagecreatefromstring')) {
                        $fail(__('soil_treatments.validation.image'));

                        return;
                    }
                    $image = @imagecreatefromstring(file_get_contents($value->getPathname()));
                    if ($image === false) {
                        $fail(__('soil_treatments.validation.image'));
                    } else {
                        imagedestroy($image);
                    }
                }],
            'retain_image_ids' => ['sometimes', 'array', 'list', 'max:'.$max],
            'retain_image_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'remove_image_ids' => ['sometimes', 'array', 'list', 'max:'.$max],
            'remove_image_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'image_order' => ['sometimes', 'array', 'list', 'max:'.$max],
            'image_order.*' => ['required', 'string', 'distinct', 'regex:/^(?:id:[1-9][0-9]*|new:[a-zA-Z0-9_-]{1,50})$/D'],
        ];
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator): void {
            foreach (array_keys((array) $this->file('images', [])) as $key) {
                if (! preg_match('/^[a-zA-Z0-9_-]{1,50}$/D', (string) $key)) {
                    $validator->errors()->add('images', __('soil_treatments.validation.image_keys'));
                }
            }
        }];
    }
}
