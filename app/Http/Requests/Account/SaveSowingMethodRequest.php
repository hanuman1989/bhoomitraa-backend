<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Saves the crop's sowing method. Whether the method is available for the crop is checked in the
 * controller, inside the saving transaction. The revision is the one the dialog was loaded with.
 */
class SaveSowingMethodRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped activity lookup (404 for other farmers). */
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        return [
            'sowing_method' => ['required', 'string', 'max:40'],
            'revision' => ['required', 'string', 'max:64'],
        ];
    }

    public function messages(): array
    {
        return [
            'sowing_method' => __('crop_timeline.sowing_method.required'),
            'revision' => __('crop_timeline.sowing_method.changed'),
        ];
    }
}
