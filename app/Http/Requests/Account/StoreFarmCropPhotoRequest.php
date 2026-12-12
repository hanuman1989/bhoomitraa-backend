<?php

namespace App\Http\Requests\Account;

use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

class StoreFarmCropPhotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        return [
            'farm_crop_cycle_id' => ['required', 'integer'],
            'activity_id' => ['required', 'integer'],
            'photos' => ['required', 'array', 'min:1', 'max:5'],
            'photos.*' => ['required', 'array:image,photo_date,notes'],
            'photos.*.image' => ['bail', 'required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:5120',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }
                    $image = @imagecreatefromstring(file_get_contents($value->getPathname()));
                    if ($image === false) {
                        $fail(__('photos.invalid_image'));
                    } else {
                        imagedestroy($image);
                    }
                }],
            'photos.*.photo_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(config('crop_timeline.timezone'))->toDateString()],
            'photos.*.notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $cycle = FarmCropCycle::query()->ownedBy((int) $this->user('user')->id)->find($this->integer('farm_crop_cycle_id'));
            if (! $cycle) {
                $validator->errors()->add('farm_crop_cycle_id', __('photos.invalid_cycle'));

                return;
            }
            $activity = FarmCropActivity::query()->where('farm_crop_cycle_id', $cycle->id)->with('template')->find($this->integer('activity_id'));
            if (! $activity) {
                $validator->errors()->add('activity_id', __('photos.invalid_activity'));

                return;
            }
            if (! $activity->template->allow_attachments) {
                $validator->errors()->add('activity_id', __('photos.disabled'));
            }
        }];
    }

    public function messages(): array
    {
        return ['photos.max' => __('photos.limit'), 'photos.*.image.*' => __('photos.invalid_image'), 'photos.*.photo_date.*' => __('photos.invalid_date'), 'photos.*.notes.*' => __('photos.invalid_notes'), 'photos.required' => __('photos.required'), 'photos.*.*' => __('photos.invalid_item')];
    }
}
