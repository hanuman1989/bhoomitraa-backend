<?php

namespace App\Http\Requests\Account;

/** The preview fields plus optional notes and the plan revision the dialog loaded (0 before the first save). */
class SaveFieldLayoutRequest extends PreviewFieldLayoutRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'notes' => ['nullable', 'string', 'max:1000'],
            'revision' => ['required', 'integer', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'notes' => __('field_layout.validation.notes'),
            'revision' => __('field_layout.conflicts.stale_revision'),
        ];
    }
}
