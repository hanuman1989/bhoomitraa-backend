<?php

namespace App\Http\Requests\Admin;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class SaveSoilProblemImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-soil-problems') ?? false;
    }

    public function rules(): array
    {
        return ['image' => ['required', ...self::imageRules()]];
    }

    /** @return list<mixed> */
    public static function imageRules(): array
    {
        return ['bail', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp',
            'max:'.config('soil_problems.images.max_kb'),
            static function (string $attribute, mixed $value, Closure $fail): void {
                if (! $value instanceof UploadedFile) {
                    return;
                }
                $size = @getimagesize($value->getPathname());
                if ($size === false || config('soil_problems.images.max_pixels') < $size[0] * $size[1] || ! function_exists('imagecreatefromstring')) {
                    $fail(__('soil_problems.validation.image_content', ['max' => config('soil_problems.images.max_pixels')]));

                    return;
                }
                $image = @imagecreatefromstring(file_get_contents($value->getPathname()));
                if ($image === false) {
                    $fail(__('soil_problems.validation.image_content', ['max' => config('soil_problems.images.max_pixels')]));
                } else {
                    imagedestroy($image);
                }
            }];
    }
}
