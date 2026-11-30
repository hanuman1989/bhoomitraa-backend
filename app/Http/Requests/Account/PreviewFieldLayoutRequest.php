<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A layout and its values, in metres and counts. Whether the layout fits the crop and the values fit
 * the layout is checked by FieldLayoutService with the layout registry.
 */
class PreviewFieldLayoutRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped activity lookup (404 for other farmers). */
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        return [
            'crop_field_layout_id' => ['required', 'integer', 'min:1'],
            'configuration' => ['present', 'array'],
        ];
    }

    public function messages(): array
    {
        return [
            'crop_field_layout_id' => __('field_layout.validation.layout_required'),
            'configuration' => __('field_layout.validation.configuration'),
        ];
    }
}
